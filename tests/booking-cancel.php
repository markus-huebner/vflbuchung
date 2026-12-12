<?php
declare(strict_types=1);

use App\BookingService;
use App\Config;
use App\Database;
use App\Mailer;

require getcwd() . '/www/vendor/autoload.php';

$config = Config::fromEnvironment('/dev/null', '/dev/null');
if (!preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME'))) {
    throw new RuntimeException('Run this test only against a dedicated test database.');
}
$pdo = Database::connect($config);
$service = new BookingService($pdo, new Mailer($config), $config);
$pdo->exec("INSERT INTO users (username, name, role, status) VALUES ('manager', 'Test Manager', 'manager', 'active')");
$manager = ['id' => (int) $pdo->lastInsertId(), 'role' => 'manager'];

foreach (['pitch', 'pitch', 'cabin'] as $index => $type) {
    $statement = $pdo->prepare(
        'INSERT INTO resources (category_id, name) SELECT id, :name FROM resource_categories WHERE code = :type'
    );
    $statement->execute(['name' => $type . $index, 'type' => $type]);
    $resources[] = (int) $pdo->lastInsertId();
}

$singleBooking = $service->create([
    'event_type' => 'training',
    'resource_mode' => 'pitch',
    'resource_ids' => [$resources[0], $resources[1]],
    'cabin_ids' => [$resources[2]],
    'title' => 'Multiple resource booking',
    'starts_at' => '2033-04-01T10:00',
    'ends_at' => '2033-04-01T11:00',
    'frequency' => 'none',
], $manager);
$pendingChange = $pdo->prepare(
    "INSERT INTO booking_change_requests
        (occurrence_id, kind, scope, payload, snapshot, status)
     VALUES (:occurrence_id, 'change', 'one', '{}', '{}', 'pending')"
);
$pendingChange->execute(['occurrence_id' => $singleBooking['occurrence_id']]);
$pendingChangeId = (int) $pdo->lastInsertId();
$singleAssignments = $pdo->prepare(
    'SELECT id FROM booking_resource_assignments WHERE occurrence_id = :occurrence_id ORDER BY id'
);
$singleAssignments->execute(['occurrence_id' => $singleBooking['occurrence_id']]);
$service->cancel((int) $singleAssignments->fetchColumn(), $manager);
$remainingBooking = $pdo->prepare(
    'SELECT
        (SELECT COUNT(*) FROM booking_occurrences WHERE id = :occurrence_id) AS occurrences,
        (SELECT COUNT(*) FROM booking_resource_assignments WHERE occurrence_id = :assignment_occurrence_id) AS assignments,
        (SELECT COUNT(*) FROM booking_cabin_assignments WHERE occurrence_id = :cabin_occurrence_id) AS cabins'
);
$remainingBooking->execute([
    'occurrence_id' => $singleBooking['occurrence_id'],
    'assignment_occurrence_id' => $singleBooking['occurrence_id'],
    'cabin_occurrence_id' => $singleBooking['occurrence_id'],
]);
$remainingCounts = $remainingBooking->fetch(PDO::FETCH_ASSOC);
if (array_map('intval', $remainingCounts) !== ['occurrences' => 0, 'assignments' => 0, 'cabins' => 0]) {
    throw new RuntimeException('Deleting a booking must remove every pitch and cabin assignment.');
}
$pendingChangeCount = $pdo->prepare(
    'SELECT COUNT(*) FROM booking_change_requests WHERE id = :id'
);
$pendingChangeCount->execute(['id' => $pendingChangeId]);
if ((int) $pendingChangeCount->fetchColumn() !== 0) {
    throw new RuntimeException('Deleting a booking must remove its pending change request.');
}

$created = $service->create([
    'event_type' => 'training',
    'resource_mode' => 'pitch',
    'resource_ids' => [$resources[0], $resources[1]],
    'cabin_ids' => [$resources[2]],
    'title' => 'Recurring booking',
    'starts_at' => '2033-05-01T10:00',
    'ends_at' => '2033-05-01T11:00',
    'frequency' => 'daily',
    'limit_type' => 'count',
    'count' => 4,
], $manager);
$query = $pdo->prepare(
    'SELECT o.occurrence_no, a.id, a.resource_id FROM booking_occurrences o
     JOIN booking_resource_assignments a ON a.occurrence_id = o.id
     WHERE o.group_id = :group_id ORDER BY o.occurrence_no, a.resource_id'
);
$query->execute(['group_id' => $created['group_id']]);
$before = $query->fetchAll();
$target = array_values(array_filter(
    $before,
    static fn(array $row): bool => (int) $row['occurrence_no'] === 1 && (int) $row['resource_id'] === $resources[0]
));
if (count($target) !== 1) {
    throw new RuntimeException('Could not find the second occurrence.');
}
$result = $service->cancel((int) $target[0]['id'], $manager, 'future');
$query->execute(['group_id' => $created['group_id']]);
$after = $query->fetchAll();
if ($result['cancelled'] !== 3 || count($after) !== 2) {
    throw new RuntimeException('Future cancellation did not remove all selected and later booking occurrences.');
}
foreach ($after as $row) {
    if ((int) $row['occurrence_no'] !== 0) {
        throw new RuntimeException('A future booking occurrence was not removed.');
    }
}
$cabins = $pdo->prepare(
    'SELECT COUNT(*) FROM booking_cabin_assignments c JOIN booking_occurrences o ON o.id = c.occurrence_id
     WHERE o.group_id = :group_id'
);
$cabins->execute(['group_id' => $created['group_id']]);
if ((int) $cabins->fetchColumn() !== 1) {
    throw new RuntimeException('Future cancellation must remove cabins from every deleted occurrence.');
}

$service->cancel((int) $after[0]['id'], $manager);
$query->execute(['group_id' => $created['group_id']]);
$remaining = $query->fetchAll();
$cabins->execute(['group_id' => $created['group_id']]);
if ($remaining !== [] || (int) $cabins->fetchColumn() !== 0) {
    throw new RuntimeException('Deleting a booking occurrence must remove all its assignments and cabins.');
}
$group = $pdo->prepare('SELECT COUNT(*) FROM booking_groups WHERE id = :group_id');
$group->execute(['group_id' => $created['group_id']]);
if ((int) $group->fetchColumn() !== 0) {
    throw new RuntimeException('Deleting the last booking occurrence must remove the empty series.');
}
echo "Booking cancellation checks passed.\n";
