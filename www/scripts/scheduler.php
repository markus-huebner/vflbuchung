<?php
declare(strict_types=1);

$timeZone = new DateTimeZone('Europe/Berlin');
$startedAt = new DateTimeImmutable('now', $timeZone);
fwrite(STDOUT, 'Scheduler gestartet: ' . $startedAt->format('d.m.Y H:i:s P') . "\n");
register_shutdown_function(static function () use ($timeZone): void {
    $finishedAt = new DateTimeImmutable('now', $timeZone);
    fwrite(STDOUT, 'Scheduler beendet: ' . $finishedAt->format('d.m.Y H:i:s P') . "\n");
});

$lock = fopen(dirname(__DIR__) . '/config/scheduler.lock', 'c');
if ($lock === false) {
    fwrite(STDERR, "Scheduler-Sperrdatei konnte nicht geöffnet werden.\n");
    exit(1);
}

$wouldBlock = 0;
if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
    fclose($lock);
    if ($wouldBlock) {
        fwrite(STDOUT, "Scheduler läuft bereits; dieser Aufruf wird übersprungen.\n");
        exit(0);
    }
    fwrite(STDERR, "Scheduler-Sperre konnte nicht gesetzt werden.\n");
    exit(1);
}

$tasks = [
    'Buchungsbenachrichtigungen' => __DIR__ . '/booking-notifications.php',
    'Abgelaufene Anmeldeereignisse' => __DIR__ . '/user-login-activity-cleanup.php',
];
$timeLimitSeconds = 3600;
$deadline = hrtime(true) + $timeLimitSeconds * 1_000_000_000;
$failed = false;
foreach ($tasks as $name => $script) {
    $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
    if ($remaining <= 0) {
        fwrite(STDERR, "Scheduler-Zeitlimit von {$timeLimitSeconds} Sekunden überschritten.\n");
        $failed = true;
        break;
    }

    $process = proc_open(
        ['timeout', '--signal=KILL', sprintf('%.3Fs', max(0.001, $remaining)), PHP_BINARY, $script],
        [STDIN, STDOUT, STDERR],
        $pipes
    );
    if (!is_resource($process)) {
        fwrite(STDERR, "Scheduler-Aufgabe {$name} konnte nicht gestartet werden.\n");
        $failed = true;
        continue;
    }
    $status = proc_close($process);
    if (hrtime(true) >= $deadline) {
        fwrite(STDERR, "Scheduler-Zeitlimit von {$timeLimitSeconds} Sekunden überschritten; Aufgabe {$name} beendet.\n");
        $failed = true;
        break;
    }
    if ($status !== 0) {
        fwrite(STDERR, "Scheduler-Aufgabe {$name} fehlgeschlagen (Exitcode {$status}).\n");
        $failed = true;
    }
}

flock($lock, LOCK_UN);
fclose($lock);
exit($failed ? 1 : 0);
