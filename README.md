# PHP Task Scheduler

A dependency-free task scheduler for PHP: register named tasks with cron expressions and run the ones that are due. One line in your system crontab (every minute) is all it takes — no daemon, no database, no framework.

## Usage

```php
require 'src/Scheduler.php';

use Azanumer\TaskScheduler\Scheduler;

$scheduler = new Scheduler('/var/lib/myapp/scheduler-state.json');
$scheduler->setLogger(function ($msg) { error_log($msg); });

$scheduler->schedule('cleanup', '30 3 * * *', function () {
    // Delete old temp files...
});

$scheduler->schedule('morning-report', '0 9 * * MON-FRI', function () {
    // Email the daily sales summary...
});

$scheduler->schedule('heartbeat', '*/5 * * * *', function () {
    // Ping the uptime monitor...
});

// Run everything that is due right now.
$scheduler->runDue();
```

System crontab (every minute):

```
* * * * * php /var/www/myapp/run-scheduler.php
```

## Cron expressions

Standard 5-field cron (`minute hour day-of-month month day-of-week`), with lists (`1,15`), ranges (`9-17`), steps (`*/5`, `0-30/10`), month/day names (`JAN`, `MON-FRI`), and shortcuts: `@hourly`, `@daily`, `@midnight`, `@weekly`, `@monthly`, `@yearly`, `@annually`.

Day-of-month and day-of-week follow the standard cron OR rule: when both are restricted, a day matches if *either* matches. Sunday is both `0` and `7`.

## How it works

- **State file** — last-run timestamps are stored as JSON and written atomically (temp file + rename), so a task never runs twice for the same minute even if the system cron fires twice.
- **Lock file** — `flock()` prevents overlapping runs; a second process logs a message and exits cleanly.
- **Errors** — a failing task is reported via `onError($name, $e)` and skipped until its next due minute; without a handler the exception is rethrown.
- **Force run** — `$scheduler->run('cleanup')` runs a task regardless of schedule.

## API

| Method | Purpose |
|---|---|
| `schedule($name, $expression, $task, $args = [])` | Register a task. |
| `runDue($now = null)` | Run all due tasks. Returns `name => return value`. |
| `run($name, $now = null)` | Run one task now, ignoring its schedule. |
| `isDue($name, $now = null)` / `dueTasks($now = null)` | Check what is due. |
| `getLastRun($name)` | Last-run Unix timestamp, or `null`. |
| `clearState()` | Forget all last-run times. |
| `setLogger($callable)` / `onError($callable)` | Logging and error handling. |

## Requirements

PHP 7.4+, no dependencies. Run the example with `php examples/scheduler-example.php`.

MIT licensed.
