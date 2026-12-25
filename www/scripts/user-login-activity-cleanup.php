<?php
declare(strict_types=1);

use App\Config;
use App\Database;
use App\DatabaseSetup;

require dirname(__DIR__) . '/vendor/autoload.php';

$setup = new DatabaseSetup(Database::connect(Config::fromEnvironment()));
$deleted = $setup->purgeExpiredUserLoginEvents();
fwrite(STDOUT, sprintf("Abgelaufene Anmeldeereignisse gelöscht: %d\n", $deleted));
