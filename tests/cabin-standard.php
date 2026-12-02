<?php
declare(strict_types=1);

use App\Config;
use App\Database;
use App\DatabaseSetup;
use App\ResourceService;

require getcwd() . '/www/vendor/autoload.php';

$config = Config::fromEnvironment('/dev/null', '/dev/null');
if (!preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME'))) {
    throw new RuntimeException('Run this test only against a dedicated vflbuchung_test_* database.');
}
$pdo = Database::connect($config);
$pdo->exec("INSERT INTO resources (category_id, name) SELECT id, 'Bestehend' FROM resource_categories WHERE code = 'cabin'");
$pdo->exec("INSERT INTO resources (category_id, name) SELECT id, 'Bestehender Platz' FROM resource_categories WHERE code = 'pitch'");
$pdo->exec('ALTER TABLE resources DROP COLUMN is_standard_cabin');
$pdo->exec('ALTER TABLE resources DROP COLUMN is_booking_pitch');
$setup = new DatabaseSetup($pdo);
$setup->migrate();
$service = new ResourceService($pdo);

function checkStandard(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$existing = array_column($service->all(true), null, 'name')['Bestehend'];
checkStandard((int) $existing['is_standard_cabin'] === 1, 'Existing cabins must become standard after migration.');
checkStandard(in_array('Bestehender Platz', array_column($service->all(true), 'name'), true),
    'Existing pitches must remain configured resources after migration.');
$setup->migrate();
$service->save('cabin', 'Nicht Standard', null, false);
$service->save('cabin', 'Standard');
$cabins = array_column($service->all(true), null, 'name');
checkStandard((int) $cabins['Nicht Standard']['is_standard_cabin'] === 0, 'New cabins must persist an unchecked flag.');
checkStandard((int) $cabins['Standard']['is_standard_cabin'] === 1, 'New cabins must default to standard.');
$id = (int) $cabins['Nicht Standard']['id'];
$service->save('', 'Umbenannt', $id, true);
$service->save('', 'Umbenannt', $id);
$cabins = array_column($service->all(true), null, 'name');
checkStandard((int) $cabins['Umbenannt']['is_standard_cabin'] === 1, 'The edit flag must persist and remain unchanged when omitted.');
$service->save('', 'Umbenannt', $id, false);
$cabins = array_column($service->all(true), null, 'name');
checkStandard((int) $cabins['Umbenannt']['is_standard_cabin'] === 0, 'The edit flag must be clearable.');
$pdo->exec("INSERT INTO resources (category_id, name, is_booking_cabin) SELECT id, 'Frei' , 1 FROM resource_categories WHERE code = 'cabin'");
$service->save('cabin', 'Frei', null, false);
$cabins = array_column($service->all(true), null, 'name');
checkStandard((int) $cabins['Frei']['is_standard_cabin'] === 0, 'Promoted custom cabins must honor the selected flag.');
echo "Cabin standard checks passed.\n";
