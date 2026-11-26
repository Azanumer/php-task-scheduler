<?php
/**
 * Dependency-free task scheduler.
 *
 * Register named tasks with a cron expression and run the ones that are
 * due. Last-run times are kept in a small JSON state file so a task is
 * never run twice for the same minute, and a flock lock file prevents
 * overlapping runs (e.g. two cron invocations at the same time).
 *
 * Typical usage — one line in your system crontab, every minute:
 *
 *     * * * * * php /path/to/run-scheduler.php
 *
 * and run-scheduler.php just calls (new Scheduler())->runDue().
 *
 * PHP 7.4+, no dependencies.
 */

declare(strict_types=1);

namespace Azanumer\TaskScheduler;

use InvalidArgumentException;
use RuntimeException;

class Scheduler
{
    /** @var array<string, array{expression: string, task: callable, args: array}> */
    private $tasks = array();

    /** @var string|null Path to the JSON state file (last-run timestamps). */
    private $stateFile;

    /** @var string|null Path to the flock lock file. */
    private $lockFile;

    /** @var callable|null Logger receiving a string message. */
    private $logger;

    /** @var callable|null Called as ($name, Throwable $e) when a task throws. */
    private $onError;

    /** @var array<string, int> Last-run Unix timestamps, loaded lazily. */
    private $lastRuns = array();

    private $stateLoaded = false;

    /**
     * @param string|null $stateFile Path to the JSON state file. Defaults to
     *                               scheduler-state.json next to this file.
     * @param string|null $lockFile  Path to the lock file. Defaults to
     *                               scheduler.lock next to this file.
     */
    public function __construct($stateFile = null, $lockFile = null)
    {
        $dir = __DIR__;
        $this->stateFile = $stateFile !== null ? $stateFile : $dir . '/scheduler-state.json';
        $this->lockFile  = $lockFile !== null ? $lockFile : $dir . '/scheduler.lock';
    }

    /**
     * Register a task.
     *
     * @param string   $name       Unique task name (letters, digits, -, _).
     * @param string   $expression Cron expression (5 fields) or a shortcut:
     *                             @hourly, @daily, @midnight, @weekly,
     *                             @monthly, @yearly, @annually.
     * @param callable $task       Called as $task(...$args) when due.
     * @param array    $args       Arguments passed to the task.
     * @return $this
     */
    public function schedule($name, $expression, callable $task, array $args = array())
    {
        if (!preg_match('/^[A-Za-z0-9_.-]+$/', $name)) {
            throw new InvalidArgumentException("Invalid task name: {$name}");
        }
        $this->validateExpression($this->expandShortcut($expression));
        $this->tasks[$name] = array(
            'expression' => $expression,
            'task'       => $task,
            'args'       => $args,
        );
        return $this;
    }

    /**
     * Set a logger callable receiving a string message.
     *
     * @return $this
     */
    public function setLogger(callable $logger)
    {
        $this->logger = $logger;
        return $this;
    }

    /**
     * Set an error handler called as ($name, Throwable $e) when a task throws.
     * Without a handler the exception is rethrown after being logged.
     *
     * @return $this
     */
    public function onError(callable $handler)
    {
        $this->onError = $handler;
        return $this;
    }

    /**
     * Is a task due at the given time?
     *
     * A task is due when the cron expression matches the minute AND it has
     * not already run in that same minute (prevents double-runs when the
     * system cron fires twice).
     *
     * @param string   $name Task name.
     * @param int|null $now  Unix timestamp (default: now).
     * @return bool
     */
    public function isDue($name, $now = null)
    {
        if (!isset($this->tasks[$name])) {
            throw new InvalidArgumentException("Unknown task: {$name}");
        }
        $now = $now !== null ? $now : time();
        $now = $now - ($now % 60); // Align to the minute.
        if (!$this->matches($this->expandShortcut($this->tasks[$name]['expression']), $now)) {
            return false;
        }
        $last = $this->getLastRun($name);
        return $last === null || $last < $now;
    }

    /**
     * Names of all tasks due at the given time.
     *
     * @param int|null $now Unix timestamp (default: now).
     * @return string[]
     */
    public function dueTasks($now = null)
    {
        $due = array();
        foreach (array_keys($this->tasks) as $name) {
            if ($this->isDue($name, $now)) {
                $due[] = $name;
            }
        }
        return $due;
    }

    /**
     * Run every due task (with a flock so two processes never overlap).
     *
     * @param int|null $now Unix timestamp (default: now).
     * @return array<string, mixed> Task name => return value (or null on error).
     */
    public function runDue($now = null)
    {
        $now = $now !== null ? $now : time();
        $lock = fopen($this->lockFile, 'c+');
        if ($lock === false) {
            throw new RuntimeException("Cannot open lock file: {$this->lockFile}");
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $this->log('Scheduler: another run is already in progress, skipping.');
            return array();
        }
        try {
            $results = array();
            foreach ($this->dueTasks($now) as $name) {
                $results[$name] = $this->runTask($name, $now);
            }
            $this->saveState();
            return $results;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Run one task by name, regardless of whether it is due.
     *
     * @param string   $name Task name.
     * @param int|null $now  Unix timestamp (default: now).
     * @return mixed Task return value (or null on error).
     */
    public function run($name, $now = null)
    {
        if (!isset($this->tasks[$name])) {
            throw new InvalidArgumentException("Unknown task: {$name}");
        }
        $now = $now !== null ? $now : time();
        $result = $this->runTask($name, $now);
        $this->saveState();
        return $result;
    }

    /**
     * Last-run Unix timestamp for a task, or null if it never ran.
     *
     * @param string $name Task name.
     * @return int|null
     */
    public function getLastRun($name)
    {
        $this->loadState();
        return isset($this->lastRuns[$name]) ? (int) $this->lastRuns[$name] : null;
    }

    /**
     * Forget all last-run times (next runDue() runs every matching task).
     */
    public function clearState()
    {
        $this->lastRuns = array();
        $this->stateLoaded = true;
        @unlink($this->stateFile);
    }

    // -- internals -------------------------------------------------------

    private function runTask($name, $now)
    {
        $now = $now - ($now % 60);
        $this->log("Scheduler: running '{$name}'.");
        try {
            $result = call_user_func_array($this->tasks[$name]['task'], $this->tasks[$name]['args']);
        } catch (\Throwable $e) {
            $this->log("Scheduler: task '{$name}' failed: " . $e->getMessage());
            if ($this->onError !== null) {
                call_user_func($this->onError, $name, $e);
                $this->lastRuns[$name] = $now; // Do not retry in the same minute.
                return null;
            }
            throw $e;
        }
        $this->lastRuns[$name] = $now;
        return $result;
    }

    private function log($message)
    {
        if ($this->logger !== null) {
            call_user_func($this->logger, $message);
        }
    }

    private function loadState()
    {
        if ($this->stateLoaded) {
            return;
        }
        $this->stateLoaded = true;
        if (!file_exists($this->stateFile)) {
            return;
        }
        $data = json_decode((string) file_get_contents($this->stateFile), true);
        if (is_array($data)) {
            foreach ($data as $name => $ts) {
                $this->lastRuns[$name] = (int) $ts;
            }
        }
    }

    private function saveState()
    {
        $this->loadState();
        $tmp = $this->stateFile . '.' . getmypid() . '.tmp';
        if (file_put_contents($tmp, json_encode($this->lastRuns)) === false) {
            throw new RuntimeException("Cannot write state file: {$this->stateFile}");
        }
        rename($tmp, $this->stateFile); // Atomic replace.
    }

    // -- cron expressions -------------------------------------------------

    private static $shortcuts = array(
        '@hourly'   => '0 * * * *',
        '@daily'    => '0 0 * * *',
        '@midnight' => '0 0 * * *',
        '@weekly'   => '0 0 * * 0',
        '@monthly'  => '0 0 1 * *',
        '@yearly'   => '0 0 1 1 *',
        '@annually' => '0 0 1 1 *',
    );

    private function expandShortcut($expression)
    {
        $expression = trim($expression);
        return isset(self::$shortcuts[$expression]) ? self::$shortcuts[$expression] : $expression;
    }

    private function validateExpression($expression)
    {
        $fields = preg_split('/\s+/', trim($expression));
        if (count($fields) !== 5) {
            throw new InvalidArgumentException("Cron expression must have 5 fields: {$expression}");
        }
        $limits = array(array(0, 59), array(0, 23), array(1, 31), array(1, 12), array(0, 7));
        $names  = array(array(), array(), array(), array(
            'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
            'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
        ), array(
            'sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6,
        ));
        foreach ($fields as $i => $field) {
            $this->parseField($field, $limits[$i][0], $limits[$i][1], $names[$i]);
        }
    }

    /**
     * Parse one cron field into a set of allowed values.
     *
     * @return array<int, bool>
     */
    private function parseField($field, $min, $max, array $names)
    {
        $allowed = array();
        foreach (explode(',', $field) as $part) {
            $step = 1;
            if (strpos($part, '/') !== false) {
                list($range, $step) = explode('/', $part, 2);
                $step = (int) $step;
                if ($step < 1) {
                    throw new InvalidArgumentException("Invalid step in cron field: {$field}");
                }
                $part = $range;
            } else {
                $range = $part;
            }
            if ($range === '*') {
                $from = $min;
                $to   = $max;
            } elseif (strpos($range, '-') !== false) {
                list($from, $to) = explode('-', $range, 2);
                $from = $this->fieldValue($from, $names);
                $to   = $this->fieldValue($to, $names);
            } else {
                $from = $this->fieldValue($range, $names);
                $to   = $from;
            }
            if ($from < $min || $to > $max || $from > $to) {
                throw new InvalidArgumentException("Cron field out of range: {$field}");
            }
            for ($v = $from; $v <= $to; $v += $step) {
                $allowed[$v] = true;
            }
        }
        if (empty($allowed)) {
            throw new InvalidArgumentException("Empty cron field: {$field}");
        }
        return $allowed;
    }

    private function fieldValue($token, array $names)
    {
        $lower = strtolower(trim($token));
        if (isset($names[$lower])) {
            return $names[$lower];
        }
        if (!is_numeric($token)) {
            throw new InvalidArgumentException("Invalid cron value: {$token}");
        }
        return (int) $token;
    }

    /**
     * Does the expression match this minute?
     *
     * Day-of-month and day-of-week follow the standard cron OR rule: when
     * both are restricted (not "*"), the day matches if EITHER matches.
     */
    private function matches($expression, $timestamp)
    {
        $fields = preg_split('/\s+/', trim($expression));
        $date   = getdate($timestamp);
        $limits = array(array(0, 59), array(0, 23), array(1, 31), array(1, 12), array(0, 7));
        $names  = array(array(), array(), array(), array(
            'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
            'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
        ), array(
            'sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6,
        ));
        $sets = array();
        foreach ($fields as $i => $field) {
            $sets[$i] = $this->parseField($field, $limits[$i][0], $limits[$i][1], $names[$i]);
        }
        // Sunday is both 0 and 7 in cron.
        if (isset($sets[4][7])) {
            $sets[4][0] = true;
        }

        if (!isset($sets[0][$date['minutes']])) {
            return false;
        }
        if (!isset($sets[1][$date['hours']])) {
            return false;
        }
        if (!isset($sets[3][$date['mon']])) {
            return false;
        }
        $domRestricted = $fields[2] !== '*';
        $dowRestricted = $fields[4] !== '*';
        $domMatch = isset($sets[2][$date['mday']]);
        $dowMatch = isset($sets[4][$date['wday']]);
        if ($domRestricted && $dowRestricted) {
            if (!$domMatch && !$dowMatch) {
                return false;
            }
        } elseif ($domRestricted) {
            if (!$domMatch) {
                return false;
            }
        } elseif ($dowRestricted) {
            if (!$dowMatch) {
                return false;
            }
        }
        return true;
    }
}
