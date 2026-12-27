<?php
declare(strict_types=1);

require __DIR__ . '/scheduler-runner.php';

exit(runScheduler('Push-Scheduler', 'push-scheduler.lock', [
    'Push-Benachrichtigungen' => __DIR__ . '/push-notifications.php',
]));
