<?php
declare(strict_types=1);

require getcwd() . '/www/vendor/autoload.php';

$config = App\Config::fromEnvironment('/dev/null', '/dev/null');
if (!preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME'))) {
    http_response_code(500);
    exit('An isolated booking test database is required.');
}
date_default_timezone_set('Europe/Berlin');
App\Security::startSession();
(new App\Application($config, App\Database::connect($config)))->run();
