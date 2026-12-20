<?php
declare(strict_types=1);

use App\BookingNotificationService;
use App\Config;
use App\Database;
use App\DatabaseSetup;
use App\Mailer;

require dirname(__DIR__) . '/www/vendor/autoload.php';

$config = Config::fromEnvironment();
$pdo = Database::connect($config);
$setup = new DatabaseSetup($pdo);
$setup->migrate();
if (!$setup->status()['schema_complete']) {
    fwrite(STDOUT, "Benachrichtigungs-Scheduler wartet auf die abgeschlossene Einrichtung.\n");
    exit(0);
}

$result = (new BookingNotificationService($pdo, new Mailer($config), $config))->processScheduled();
fwrite(
    STDOUT,
    sprintf(
        "Benachrichtigungen versendet: %d Empfänger, %d Einträge; Fehler: %d\n",
        $result['sent_recipients'],
        $result['sent_notifications'],
        count($result['errors'])
    )
);
foreach ($result['errors'] as $error) {
    error_log($error);
}
exit($result['errors'] === [] ? 0 : 1);
