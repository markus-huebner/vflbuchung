<?php
declare(strict_types=1);

require dirname(__DIR__) . '/www/vendor/autoload.php';

$config = App\Config::fromEnvironment('/dev/null', '/dev/null');
if (!preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME'))) {
    throw new RuntimeException('Run this router only against an isolated test database.');
}
App\Security::startSession();
(new App\Application($config, App\Database::connect($config)))->run();
