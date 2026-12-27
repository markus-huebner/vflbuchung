<?php
declare(strict_types=1);

use App\Config;
use App\Database;
use App\DatabaseSetup;
use App\PushService;

require dirname(__DIR__) . '/vendor/autoload.php';

date_default_timezone_set('Europe/Berlin');
$config = Config::fromEnvironment();
$pdo = Database::connect($config);
$setup = new DatabaseSetup($pdo);
if ($config->isDebug() && $setup->status()['schema_complete']) {
    $setup->migrate();
}
if (!$setup->status()['schema_complete']) {
    fwrite(STDOUT, "Push-Scheduler wartet auf die Einrichtung.\n");
    exit(0);
}
$errors = (new PushService($pdo, $config))->process(static function (int $userId, string $username): void {
    $name = json_encode($username, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (fwrite(STDOUT, "Push an Push-Dienst übergeben: Benutzer {$name} (ID {$userId})\n") === false) {
        throw new RuntimeException('Push-Empfänger konnte nicht protokolliert werden.');
    }
});
foreach ($errors as $error) {
    error_log($error);
}
fwrite(STDOUT, sprintf("Push-Scheduler: %d Fehler\n", count($errors)));
exit($errors === [] ? 0 : 1);
