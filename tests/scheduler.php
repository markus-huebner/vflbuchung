<?php
declare(strict_types=1);

$fixture = sys_get_temp_dir() . '/vfl-scheduler-test-' . bin2hex(random_bytes(8));
mkdir($fixture . '/www/scripts', 0700, true);
mkdir($fixture . '/www/config', 0700, true);
$runner = file_get_contents(dirname(__DIR__) . '/www/scripts/scheduler-runner.php');
$runner = str_replace('$timeLimitSeconds = 3600;', '$timeLimitSeconds = 1;', $runner, $replacements);
if ($replacements !== 1) {
    throw new RuntimeException('Scheduler time limit could not be shortened for the test.');
}
file_put_contents($fixture . '/www/scripts/scheduler-runner.php', $runner);
foreach (['scheduler.php', 'push-scheduler.php'] as $script) {
    copy(dirname(__DIR__) . '/www/scripts/' . $script, $fixture . '/www/scripts/' . $script);
}
file_put_contents(
    $fixture . '/www/scripts/push-notifications.php',
    '<?php echo "Push ausgeführt\n"; if (getenv("PUSH_TEST_HANG")) {'
    . ' proc_open([PHP_BINARY, __DIR__ . "/child.php"], [STDIN, STDOUT, STDERR], $pipes); sleep(30); }'
    . ' exit((int) getenv("PUSH_TEST_EXIT"));'
);
file_put_contents(
    $fixture . '/www/scripts/booking-notifications.php',
    '<?php echo "Aufgabe ausgeführt\n"; if (getenv("SCHEDULER_TEST_HANG")) {'
    . ' proc_open([PHP_BINARY, __DIR__ . "/child.php"], [STDIN, STDOUT, STDERR], $pipes); sleep(30); }'
    . ' exit((int) getenv("SCHEDULER_TEST_EXIT"));'
);
file_put_contents(
    $fixture . '/www/scripts/user-login-activity-cleanup.php',
    '<?php echo "Anmeldeereignisse bereinigt\n";'
);
file_put_contents(
    $fixture . '/www/scripts/child.php',
    '<?php sleep(3); file_put_contents(__DIR__ . "/child-survived", "alive");'
);

$run = static function (string $script = 'scheduler.php') use ($fixture): array {
    $process = proc_open(
        [PHP_BINARY, $fixture . '/www/scripts/' . $script],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Scheduler test process could not be started.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
};

$checkTimes = static function (string $stdout, string $label = 'Scheduler'): void {
    $format = '\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2} [+-]\d{2}:\d{2}';
    $label = preg_quote($label, '/');
    if (preg_match('/^' . $label . ' gestartet: (' . $format . ')$/m', $stdout, $start) !== 1
        || preg_match('/^' . $label . ' beendet: (' . $format . ')$/m', $stdout, $end) !== 1) {
        throw new RuntimeException('Each scheduler invocation must log its start and end with date and timezone.');
    }
    $startedAt = DateTimeImmutable::createFromFormat('!d.m.Y H:i:s P', $start[1]);
    $finishedAt = DateTimeImmutable::createFromFormat('!d.m.Y H:i:s P', $end[1]);
    if ($startedAt === false || $finishedAt === false || $finishedAt < $startedAt) {
        throw new RuntimeException('Scheduler timestamps must be valid and ordered.');
    }
};

try {
    putenv('SCHEDULER_TEST_EXIT=0');
    [$status, $stdout] = $run();
    if ($status !== 0 || str_contains($stdout, 'Push ausgeführt') || !str_contains($stdout, 'Aufgabe ausgeführt')
        || !str_contains($stdout, 'Anmeldeereignisse bereinigt')) {
        throw new RuntimeException('The email scheduler must run its own tasks, not push.');
    }
    $checkTimes($stdout);

    [$status, $stdout] = $run('push-scheduler.php');
    if ($status !== 0 || !str_contains($stdout, 'Push ausgeführt') || str_contains($stdout, 'Aufgabe ausgeführt')
        || str_contains($stdout, 'Anmeldeereignisse bereinigt')) {
        throw new RuntimeException('The push scheduler must run only the push task.');
    }
    $checkTimes($stdout, 'Push-Scheduler');

    $lock = fopen($fixture . '/www/config/scheduler.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Could not acquire test lock.');
    }
    [$status, $stdout] = $run();
    [$pushStatus, $pushOutput] = $run('push-scheduler.php');
    flock($lock, LOCK_UN);
    fclose($lock);
    if ($status !== 0 || !str_contains($stdout, 'läuft bereits') || str_contains($stdout, 'Aufgabe ausgeführt')) {
        throw new RuntimeException('Overlapping scheduler runs must be skipped.');
    }
    if ($pushStatus !== 0 || !str_contains($pushOutput, 'Push ausgeführt')) {
        throw new RuntimeException('The email scheduler lock must not block the push scheduler.');
    }
    $checkTimes($stdout);

    $lock = fopen($fixture . '/www/config/push-scheduler.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Could not acquire push test lock.');
    }
    [$status, $stdout] = $run('push-scheduler.php');
    [$emailStatus, $emailOutput] = $run();
    flock($lock, LOCK_UN);
    fclose($lock);
    if ($status !== 0 || !str_contains($stdout, 'läuft bereits') || str_contains($stdout, 'Push ausgeführt')
        || $emailStatus !== 0 || !str_contains($emailOutput, 'Aufgabe ausgeführt')) {
        throw new RuntimeException('The push lock must prevent overlap without blocking the email scheduler.');
    }
    $checkTimes($stdout, 'Push-Scheduler');

    putenv('SCHEDULER_TEST_EXIT=7');
    [$status, $stdout, $stderr] = $run();
    if ($status === 0 || !str_contains($stderr, 'Exitcode 7')) {
        throw new RuntimeException('Scheduler must report task failures.');
    }
    $checkTimes($stdout);

    putenv('PUSH_TEST_EXIT=7');
    [$status, $stdout, $stderr] = $run('push-scheduler.php');
    putenv('PUSH_TEST_EXIT');
    if ($status === 0 || !str_contains($stderr, 'Exitcode 7')) {
        throw new RuntimeException('The push scheduler must report task failures.');
    }
    $checkTimes($stdout, 'Push-Scheduler');

    putenv('SCHEDULER_TEST_EXIT=0');
    putenv('SCHEDULER_TEST_HANG=1');
    $start = microtime(true);
    [$status, $stdout, $stderr] = $run();
    $elapsed = microtime(true) - $start;
    putenv('SCHEDULER_TEST_HANG');
    if ($status === 0 || !str_contains($stderr, 'Zeitlimit') || $elapsed < 0.9 || $elapsed > 10) {
        throw new RuntimeException('Scheduler must terminate a hanging task at the configured deadline.');
    }
    $checkTimes($stdout);
    sleep(3);
    if (file_exists($fixture . '/www/scripts/child-survived')) {
        throw new RuntimeException('Scheduler must also terminate the task process group.');
    }

    [$status, $stdout] = $run();
    if ($status !== 0 || !str_contains($stdout, 'Aufgabe ausgeführt')) {
        throw new RuntimeException('A timed-out task must not leave the scheduler locked.');
    }
    putenv('PUSH_TEST_HANG=1');
    [$status, $stdout, $stderr] = $run('push-scheduler.php');
    putenv('PUSH_TEST_HANG');
    if ($status === 0 || !str_contains($stderr, 'Zeitlimit')) {
        throw new RuntimeException('The push scheduler must terminate a hanging task.');
    }
    $checkTimes($stdout, 'Push-Scheduler');
    sleep(3);
    if (file_exists($fixture . '/www/scripts/child-survived')) {
        throw new RuntimeException('The push scheduler must also terminate the task process group.');
    }
    [$status, $stdout] = $run('push-scheduler.php');
    if ($status !== 0 || !str_contains($stdout, 'Push ausgeführt')) {
        throw new RuntimeException('A timed-out push task must not leave the scheduler locked.');
    }
} finally {
    putenv('SCHEDULER_TEST_EXIT');
    putenv('SCHEDULER_TEST_HANG');
    putenv('PUSH_TEST_EXIT');
    putenv('PUSH_TEST_HANG');
    unlink($fixture . '/www/scripts/scheduler.php');
    unlink($fixture . '/www/scripts/push-scheduler.php');
    unlink($fixture . '/www/scripts/scheduler-runner.php');
    unlink($fixture . '/www/scripts/push-notifications.php');
    unlink($fixture . '/www/scripts/booking-notifications.php');
    unlink($fixture . '/www/scripts/user-login-activity-cleanup.php');
    unlink($fixture . '/www/scripts/child.php');
    if (file_exists($fixture . '/www/scripts/child-survived')) {
        unlink($fixture . '/www/scripts/child-survived');
    }
    unlink($fixture . '/www/config/scheduler.lock');
    unlink($fixture . '/www/config/push-scheduler.lock');
    rmdir($fixture . '/www/scripts');
    rmdir($fixture . '/www/config');
    rmdir($fixture . '/www');
    rmdir($fixture);
}

echo "Scheduler tests passed.\n";
