<?php
declare(strict_types=1);

function runScheduler(string $label, string $lockName, array $tasks): int
{
    $timeZone = new DateTimeZone('Europe/Berlin');
    $startedAt = new DateTimeImmutable('now', $timeZone);
    fwrite(STDOUT, $label . ' gestartet: ' . $startedAt->format('d.m.Y H:i:s P') . "\n");
    register_shutdown_function(static function () use ($label, $timeZone): void {
        $finishedAt = new DateTimeImmutable('now', $timeZone);
        fwrite(STDOUT, $label . ' beendet: ' . $finishedAt->format('d.m.Y H:i:s P') . "\n");
    });

    $lock = fopen(dirname(__DIR__) . '/config/' . $lockName, 'c');
    if ($lock === false) {
        fwrite(STDERR, "{$label}-Sperrdatei konnte nicht geöffnet werden.\n");
        return 1;
    }

    $wouldBlock = 0;
    if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
        fclose($lock);
        if ($wouldBlock) {
            fwrite(STDOUT, "{$label} läuft bereits; dieser Aufruf wird übersprungen.\n");
            return 0;
        }
        fwrite(STDERR, "{$label}-Sperre konnte nicht gesetzt werden.\n");
        return 1;
    }

    $timeLimitSeconds = 3600;
    $deadline = hrtime(true) + $timeLimitSeconds * 1_000_000_000;
    $failed = false;
    foreach ($tasks as $name => $script) {
        $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
        if ($remaining <= 0) {
            fwrite(STDERR, "{$label}-Zeitlimit von {$timeLimitSeconds} Sekunden überschritten.\n");
            $failed = true;
            break;
        }

        $process = proc_open(
            ['timeout', '--signal=KILL', sprintf('%.3Fs', max(0.001, $remaining)), PHP_BINARY, $script],
            [STDIN, STDOUT, STDERR],
            $pipes
        );
        if (!is_resource($process)) {
            fwrite(STDERR, "{$label}-Aufgabe {$name} konnte nicht gestartet werden.\n");
            $failed = true;
            continue;
        }
        $status = proc_close($process);
        if (hrtime(true) >= $deadline) {
            fwrite(STDERR, "{$label}-Zeitlimit von {$timeLimitSeconds} Sekunden überschritten; Aufgabe {$name} beendet.\n");
            $failed = true;
            break;
        }
        if ($status !== 0) {
            fwrite(STDERR, "{$label}-Aufgabe {$name} fehlgeschlagen (Exitcode {$status}).\n");
            $failed = true;
        }
    }

    flock($lock, LOCK_UN);
    fclose($lock);
    return $failed ? 1 : 0;
}
