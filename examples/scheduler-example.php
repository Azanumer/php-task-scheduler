<?php
/**
 * php-task-scheduler example.
 *
 * Run: php examples/scheduler-example.php
 *
 * Registers three tasks, prints which ones are due right now, and runs
 * them. Run it twice in the same minute to see the "already ran" guard:
 * the second run does nothing.
 */

require __DIR__ . '/../src/Scheduler.php';

use Azanumer\TaskScheduler\Scheduler;

$stateFile = sys_get_temp_dir() . '/scheduler-example-state.json';
@unlink($stateFile); // Start clean for the demo.

$scheduler = new Scheduler($stateFile, sys_get_temp_dir() . '/scheduler-example.lock');
$scheduler->setLogger(function ($message) {
    echo $message, PHP_EOL;
});
$scheduler->onError(function ($name, $e) {
    echo "Task '{$name}' failed: ", $e->getMessage(), PHP_EOL;
});

// Every 5 minutes.
$scheduler->schedule('heartbeat', '*/5 * * * *', function () {
    echo "  heartbeat: site is up\n";
    return true;
});

// Weekdays at 09:00.
$scheduler->schedule('morning-report', '0 9 * * MON-FRI', function () {
    echo "  morning-report: sales summary sent\n";
    return 'report-sent';
});

// Once a day at 03:30.
$scheduler->schedule('cleanup', '@daily', function () {
    echo "  cleanup: old temp files removed\n";
    return 42;
});

echo 'Due right now: ', implode(', ', $scheduler->dueTasks()) ?: '(none)', PHP_EOL;

$results = $scheduler->runDue();
echo 'Ran: ', json_encode($results), PHP_EOL;

// Force-run one task even when it is not due.
echo 'Force-running heartbeat: ';
var_export($scheduler->run('heartbeat'));
echo PHP_EOL;

// Second runDue() in the same minute: nothing is due any more.
echo 'Second runDue() in the same minute: ';
var_export($scheduler->runDue());
echo PHP_EOL;
