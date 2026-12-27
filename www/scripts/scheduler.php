<?php
declare(strict_types=1);

require __DIR__ . '/scheduler-runner.php';

exit(runScheduler('Scheduler', 'scheduler.lock', [
    'Buchungsbenachrichtigungen' => __DIR__ . '/booking-notifications.php',
    'Abgelaufene Anmeldeereignisse' => __DIR__ . '/user-login-activity-cleanup.php',
]));
