<?php
declare(strict_types=1);

use App\BookingService;
use App\Config;
use App\Database;
use App\Mailer;

require getcwd() . '/www/vendor/autoload.php';

$config = Config::fromEnvironment('/dev/null', '/dev/null');
if (!preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME'))) {
    throw new RuntimeException('Run only with an isolated booking test database.');
}
$pdo = Database::connect($config);
$service = new BookingService($pdo, new Mailer($config), $config);
foreach (['admin', 'manager', 'trainer'] as $role) {
    $pdo->prepare("INSERT INTO users (username, name, role, status) VALUES (?, ?, ?, 'active')")
        ->execute([$role, $role, $role]);
    $actors[$role] = ['id' => (int) $pdo->lastInsertId(), 'role' => $role];
}
$pdo->exec("INSERT INTO resources (category_id, name) SELECT id, 'Testplatz' FROM resource_categories WHERE code = 'pitch'");
$pitch = (int) $pdo->lastInsertId();
$create = static function (string $date, array $actor) use ($service, $pitch): array {
    return $service->create([
        'event_type' => 'training', 'resource_mode' => 'pitch', 'resource_ids' => [$pitch],
        'title' => 'Test', 'starts_at' => $date . 'T10:00', 'ends_at' => $date . 'T11:00',
        'frequency' => 'none',
    ], $actor);
};
$olderSpielplus = $create('2020-01-01', $actors['admin']);
$create('2040-01-01', $actors['admin']);
$create('2041-01-01', $actors['trainer']);
$rejected = $create('2042-01-01', $actors['trainer']);
$service->reject($service->pendingSeriesAssignmentIds($rejected['occurrence_id'], $actors['manager']), $actors['manager'], 'Test');
$spielplus = $create('2043-01-01', $actors['admin']);
$pdo->prepare('UPDATE booking_occurrences SET is_spielplus_import = 1 WHERE id IN (?, ?)')
    ->execute([$olderSpielplus['occurrence_id'], $spielplus['occurrence_id']]);

foreach ([
    static fn() => $service->deleteInPeriod('', '', 'all', $actors['manager'], true),
    static fn() => $service->deleteInPeriod('2040-01-01', '2043-01-01', 'all', $actors['manager']),
    static fn() => $service->deleteInPeriod('2040-01-01', '2043-01-01', 'confirmed', $actors['manager']),
    static fn() => $service->deleteInPeriod('', '', 'confirmed', $actors['manager'], true),
    static fn() => $service->deleteInPeriod('', '', 'all', $actors['admin']),
] as $attempt) {
    try {
        $attempt();
    } catch (RuntimeException|InvalidArgumentException $exception) {
        continue;
    }
    throw new RuntimeException('Invalid or unauthorized deletion was not rejected.');
}
if ((int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() !== 5) {
    throw new RuntimeException('Rejected attempts must not delete bookings.');
}
$managerResult = $service->deleteInPeriod('2043-01-01', '2043-01-01', 'spielplus', $actors['manager']);
if ($managerResult['affected'] !== 1
    || (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() !== 4) {
    throw new RuntimeException('Managers may delete only imported SpielPlus bookings within the selected period.');
}
$managerAllResult = $service->deleteInPeriod('', '', 'spielplus', $actors['manager'], true);
if ($managerAllResult['affected'] !== 1
    || (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() !== 3) {
    throw new RuntimeException('Managers may delete all imported SpielPlus bookings without deleting other booking types.');
}
$result = $service->deleteInPeriod('', '', 'all', $actors['admin'], true);
if ($result['affected'] !== 3 || $result['deleted'] !== 3
    || (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() !== 0
    || (int) $pdo->query('SELECT COUNT(*) FROM booking_groups')->fetchColumn() !== 0
    || (int) $pdo->query('SELECT COUNT(*) FROM booking_resource_assignments')->fetchColumn() !== 0
    || (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 3
    || (int) $pdo->query('SELECT COUNT(*) FROM resources')->fetchColumn() !== 1) {
    throw new RuntimeException('Full deletion must remove every booking but preserve users and resources.');
}
if ($service->deleteInPeriod('', '', 'all', $actors['admin'], true)['affected'] !== 0) {
    throw new RuntimeException('Repeating a full deletion must report no matches.');
}
echo "Full booking deletion checks passed.\n";
