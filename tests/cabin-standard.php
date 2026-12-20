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
$setup->applyLegacySchemaMigration();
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
$setup->applyLegacySchemaMigration();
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
$service->save('cabin', 'Sportzentrum Kabine 5', null, false);
$id = (int) array_column($service->all(true), null, 'name')['Sportzentrum Kabine 5']['id'];
$pdo->exec("INSERT INTO resources (category_id, name, is_booking_cabin) SELECT id, 'SZ Kabine 5', 1 FROM resource_categories WHERE code = 'cabin'");
$customId = (int) $pdo->lastInsertId();
$pdo->exec('INSERT INTO booking_groups () VALUES ()');
$groupId = (int) $pdo->lastInsertId();
$createOccurrence = static function (int $number) use ($pdo, $groupId): int {
    $pdo->prepare("INSERT INTO booking_occurrences (group_id, occurrence_no, event_type, title, starts_at, ends_at, status)
                   VALUES (?, ?, 'training', 'Test', '2041-01-03 10:00:00', '2041-01-03 11:00:00', 'confirmed')")
        ->execute([$groupId, $number]);
    return (int) $pdo->lastInsertId();
};
$firstOccurrence = $createOccurrence(1);
$secondOccurrence = $createOccurrence(2);
$pdo->prepare('INSERT INTO booking_cabin_assignments (occurrence_id, cabin_id, label) VALUES (?, ?, ?)')
    ->execute([$firstOccurrence, $customId, 'Gast']);
$pdo->prepare("INSERT INTO booking_resource_assignments (occurrence_id, resource_id, status) VALUES (?, ?, 'confirmed')")
    ->execute([$secondOccurrence, $customId]);
$assignmentId = (int) $pdo->lastInsertId();
$service->save('cabin', 'SZ Kabine 5', $id, false);
$cabins = array_column($service->all(true), null, 'name');
checkStandard((int) $cabins['SZ Kabine 5']['id'] === $id && (int) $cabins['SZ Kabine 5']['is_standard_cabin'] === 0,
    'Renaming to a custom cabin name must retain the configured cabin and its flag.');
$statement = $pdo->prepare('SELECT cabin_id, label FROM booking_cabin_assignments WHERE occurrence_id = ?');
$statement->execute([$firstOccurrence]);
$cabinBooking = $statement->fetch();
checkStandard((int) $cabinBooking['cabin_id'] === $id && $cabinBooking['label'] === 'Gast',
    'Existing cabin bookings and their labels must follow the renamed cabin.');
$statement = $pdo->prepare('SELECT resource_id, status FROM booking_resource_assignments WHERE id = ?');
$statement->execute([$assignmentId]);
$resourceBooking = $statement->fetch();
checkStandard((int) $resourceBooking['resource_id'] === $id && $resourceBooking['status'] === 'confirmed',
    'Direct resource bookings must retain their assignment ID and status.');
$statement = $pdo->prepare('SELECT COUNT(*) FROM resources WHERE id = ?');
$statement->execute([$customId]);
checkStandard((int) $statement->fetchColumn() === 0, 'The merged custom resource must be removed.');

$service->save('cabin', 'Konflikt original');
$conflictId = (int) array_column($service->all(true), null, 'name')['Konflikt original']['id'];
$pdo->exec("INSERT INTO resources (category_id, name, is_booking_cabin) SELECT id, 'Konflikt frei', 1 FROM resource_categories WHERE code = 'cabin'");
$customConflictId = (int) $pdo->lastInsertId();
$overlap = $createOccurrence(3);
$statement = $pdo->prepare('INSERT INTO booking_cabin_assignments (occurrence_id, cabin_id, label) VALUES (?, ?, ?)');
$statement->execute([$overlap, $conflictId, 'Heim']);
$statement->execute([$overlap, $customConflictId, 'Gast']);
try {
    $service->save('cabin', 'Konflikt frei', $conflictId);
    throw new RuntimeException('An overlapping assignment must not be merged silently.');
} catch (RuntimeException $exception) {
    checkStandard(str_contains($exception->getMessage(), 'bereits beide'), 'A conflicting booking must be explained.');
}
$statement = $pdo->prepare('SELECT COUNT(*) FROM booking_cabin_assignments WHERE occurrence_id = ?');
$statement->execute([$overlap]);
checkStandard((int) $statement->fetchColumn() === 2, 'A conflicting merge must preserve both cabin assignments.');
$cabins = array_column($service->all(true), null, 'name');
checkStandard(isset($cabins['Konflikt original']), 'A conflicting merge must roll back the rename.');

$service->save('cabin', 'Anderer Name');
try {
    $service->save('cabin', 'Anderer Name', $conflictId);
    throw new RuntimeException('An existing configured name must not be accepted.');
} catch (RuntimeException $exception) {
    checkStandard(str_contains($exception->getMessage(), 'bereits vorhanden'), 'Duplicate configured names must be explained.');
}

$service->save('pitch', 'Platz original');
$pitchId = (int) array_column($service->all(true), null, 'name')['Platz original']['id'];
$pdo->exec("INSERT INTO resources (category_id, name, is_booking_pitch) SELECT id, 'Platz frei', 1 FROM resource_categories WHERE code = 'pitch'");
$customPitchId = (int) $pdo->lastInsertId();
$pitchOccurrence = $createOccurrence(4);
$pdo->prepare("INSERT INTO booking_resource_assignments (occurrence_id, resource_id, status) VALUES (?, ?, 'pending')")
    ->execute([$pitchOccurrence, $customPitchId]);
$pitchAssignmentId = (int) $pdo->lastInsertId();
$service->save('pitch', 'Platz frei', $pitchId);
$statement = $pdo->prepare('SELECT resource_id, status FROM booking_resource_assignments WHERE id = ?');
$statement->execute([$pitchAssignmentId]);
$pitchBooking = $statement->fetch();
checkStandard((int) $pitchBooking['resource_id'] === $pitchId && $pitchBooking['status'] === 'pending',
    'Custom pitch bookings must be reassigned without changing their status or assignment ID.');

$pdo->exec("INSERT INTO resources (category_id, name, is_booking_pitch) SELECT id, 'Platz Konflikt', 1 FROM resource_categories WHERE code = 'pitch'");
$customPitchConflictId = (int) $pdo->lastInsertId();
$pitchOverlap = $createOccurrence(5);
$statement = $pdo->prepare("INSERT INTO booking_resource_assignments (occurrence_id, resource_id, status) VALUES (?, ?, 'confirmed')");
$statement->execute([$pitchOverlap, $pitchId]);
$statement->execute([$pitchOverlap, $customPitchConflictId]);
try {
    $service->save('pitch', 'Platz Konflikt', $pitchId);
    throw new RuntimeException('An overlapping pitch assignment must not be merged silently.');
} catch (RuntimeException $exception) {
    checkStandard(str_contains($exception->getMessage(), 'bereits beide'), 'A conflicting pitch booking must be explained.');
}
$statement = $pdo->prepare('SELECT COUNT(*) FROM booking_resource_assignments WHERE occurrence_id = ?');
$statement->execute([$pitchOverlap]);
checkStandard((int) $statement->fetchColumn() === 2, 'A conflicting merge must preserve both pitch assignments.');
$pitches = array_column($service->all(true), null, 'name');
checkStandard(isset($pitches['Platz frei']), 'A conflicting pitch merge must roll back the rename.');
echo "Cabin standard checks passed.\n";
