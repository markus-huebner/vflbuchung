<?php
declare(strict_types=1);

use App\BookingService;
use App\Application;
use App\Config;
use App\Database;
use App\DatabaseSetup;
use App\Mailer;

require getcwd() . '/www/vendor/autoload.php';

$config = Config::fromEnvironment('/dev/null', '/dev/null');
if (!preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME'))) {
    throw new RuntimeException('Run only with an isolated booking test database.');
}
$pdo = Database::connect($config);
$service = new BookingService($pdo, new Mailer($config), $config);
if (($argv[1] ?? '') === '--manual-action') {
    $_SESSION['user_id'] = (int) $argv[2];
    $_SESSION['_auth_password_hash'] = 'test-hash';
    $_SESSION['csrf_token'] = 'test-token';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_GET = ['action' => 'booking-delete-period'];
    $_POST = ['_csrf' => 'test-token', 'confirmed' => 'yes', 'all_dates' => '1', 'selection' => 'manual'];
    (new ReflectionMethod(Application::class, 'handleAction'))->invoke(new Application($config, $pdo), 'booking-delete-period');
    throw new RuntimeException('The deletion action did not redirect.');
}
(new DatabaseSetup($pdo))->migrate();
foreach (['admin', 'manager', 'trainer'] as $role) {
    $pdo->prepare("INSERT INTO users (username, name, role, status, password_hash) VALUES (?, ?, ?, 'active', 'test-hash')")
        ->execute([$role, $role, $role]);
    $actors[$role] = ['id' => (int) $pdo->lastInsertId(), 'role' => $role];
}
$_SESSION['user_id'] = $actors['manager']['id'];
$_SESSION['_auth_password_hash'] = 'test-hash';
$_SESSION['csrf_token'] = 'test-token';
$_POST = ['_csrf' => 'test-token'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$application = new Application($config, $pdo);
foreach (['manager', 'trainer'] as $role) {
    $_SESSION['user_id'] = $actors[$role]['id'];
    foreach ([
        static fn() => (new ReflectionMethod(Application::class, 'renderPage'))->invoke($application, 'system-settings'),
        static fn() => (new ReflectionMethod(Application::class, 'handleAction'))->invoke($application, 'system-settings-save'),
        static fn() => (new ReflectionMethod(Application::class, 'handleAction'))->invoke($application, 'database-migrate'),
        static fn() => (new ReflectionMethod(Application::class, 'handleApi'))->invoke($application, 'system-settings-database-test'),
        static fn() => (new ReflectionMethod(Application::class, 'handleApi'))->invoke($application, 'system-settings-database-save'),
        static fn() => (new ReflectionMethod(Application::class, 'handleApi'))->invoke($application, 'system-settings-mail-test'),
        static fn() => (new ReflectionMethod(Application::class, 'handleApi'))->invoke($application, 'system-settings-mail-save'),
    ] as $attempt) {
        try {
            $attempt();
        } catch (RuntimeException $exception) {
            if (!str_contains($exception->getMessage(), 'Rechte')) {
                throw $exception;
            }
            continue;
        }
        throw new RuntimeException('Non-admins must not access or modify system settings or run database updates.');
    }
}
$_SESSION['user_id'] = $actors['admin']['id'];
ob_start();
(new ReflectionMethod(Application::class, 'renderPage'))->invoke($application, 'system-settings');
$adminPage = ob_get_clean();
if (!str_contains($adminPage, 'action=system-settings-save')
    || !str_contains($adminPage, 'action=database-migrate')
    || str_contains($adminPage, $config->get('DB_PASSWORD'))) {
    throw new RuntimeException('The admin settings page must contain both forms without displaying passwords.');
}
$dialogStart = strpos($adminPage, '<dialog id="delete-period-dialog"');
$dialogEnd = strpos($adminPage, '</dialog>', $dialogStart === false ? 0 : $dialogStart);
if ($dialogStart === false || $dialogEnd === false) {
    throw new RuntimeException('The deletion dialog is missing.');
}
$deleteDialog = substr($adminPage, $dialogStart, $dialogEnd - $dialogStart);
foreach (['value="all"', 'value="manual"', 'value="spielplus"'] as $option) {
    if (!str_contains($deleteDialog, $option)) {
        throw new RuntimeException('The deletion dialog must offer all three source selections.');
    }
}
if (str_contains($deleteDialog, 'value="confirmed"') || str_contains($deleteDialog, 'value="pending"')) {
    throw new RuntimeException('The deletion dialog must not offer status-based selections.');
}
$_POST = ['_csrf' => 'test-token'];
foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $key) {
    $_POST[$key] = $config->get($key);
}
ob_start();
(new ReflectionMethod(Application::class, 'handleApi'))->invoke($application, 'system-settings-database-test');
$databaseTest = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
if (($databaseTest['success'] ?? false) !== true) {
    throw new RuntimeException('Admins must be able to test a database connection without saving.');
}
$_POST = [
    '_csrf' => 'test-token',
    'MAIL_TRANSPORT' => 'smtp-auth', 'MAIL_HOST' => 'mailpit', 'MAIL_PORT' => '1025',
    'MAIL_USERNAME' => 'mailpit', 'MAIL_PASSWORD' => 'mailpit-local-password', 'MAIL_ENCRYPTION' => 'none',
    'MAIL_FROM' => 'booking@example.test', 'MAIL_FROM_NAME' => 'Test', 'MAIL_REPLY_TO' => '',
    'MAIL_TEST_RECIPIENT' => 'system-settings-test@example.test',
];
ob_start();
(new ReflectionMethod(Application::class, 'handleApi'))->invoke($application, 'system-settings-mail-test');
$mailTest = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
if (($mailTest['success'] ?? false) !== true) {
    throw new RuntimeException('Admins must be able to send a test email without saving.');
}
$_POST['_csrf'] = 'wrong-token';
try {
    (new ReflectionMethod(Application::class, 'handleAction'))->invoke($application, 'system-settings-save');
    throw new LogicException('Settings changes must require a valid CSRF token.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Sitzung')) {
        throw $exception;
    }
    foreach (['system-settings-database-test', 'system-settings-database-save',
        'system-settings-mail-test', 'system-settings-mail-save'] as $api) {
        try {
            (new ReflectionMethod(Application::class, 'handleApi'))->invoke($application, $api);
            throw new LogicException('Settings APIs must require a valid CSRF token.');
        } catch (RuntimeException $exception) {
            if (!str_contains($exception->getMessage(), 'Sitzung')) {
                throw $exception;
            }
        }
    }
}
unset($_SESSION['user_id'], $_SESSION['_auth_password_hash'], $_SESSION['csrf_token']);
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
    static fn() => $service->deleteInPeriod('', '', 'all', $actors['trainer'], true),
    static fn() => $service->deleteInPeriod('2040-01-01', '2043-01-01', 'manual', $actors['trainer']),
    static fn() => $service->deleteInPeriod('', '', 'all', $actors['admin']),
    static fn() => $service->deleteInPeriod('', '', 'confirmed', $actors['admin'], true),
    static fn() => $service->deleteInPeriod('', '', 'pending', $actors['admin'], true),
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
$managerResult = $service->deleteInPeriod('2041-01-01', '2041-01-01', 'manual', $actors['manager']);
if ($managerResult['affected'] !== 1
    || (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() !== 4
    || (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences WHERE is_spielplus_import = 1')->fetchColumn() !== 2) {
    throw new RuntimeException('Manual deletion within a period must include requests and retain imported games.');
}
$orphan = $create('2044-01-01', $actors['admin']);
$pdo->prepare('DELETE FROM booking_resource_assignments WHERE occurrence_id = ?')->execute([$orphan['occurrence_id']]);
$process = proc_open([PHP_BINARY, __FILE__, '--manual-action', (string) $actors['manager']['id']], [
    0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
], $pipes);
if (!is_resource($process)) {
    throw new RuntimeException('Could not start the deletion action test.');
}
fclose($pipes[0]);
$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
if (proc_close($process) !== 0
    || (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() !== 2
    || (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences WHERE is_spielplus_import = 1')->fetchColumn() !== 2) {
    throw new RuntimeException('The all-dates manual action must delete confirmed, closed and unassigned manual appointments only: ' . $output);
}
$create('2043-01-01', $actors['admin']);
$managerResult = $service->deleteInPeriod('2043-01-01', '2043-01-01', 'spielplus', $actors['manager']);
if ($managerResult['affected'] !== 1
    || (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() !== 2) {
    throw new RuntimeException('Deleting imported games within a period must retain manual appointments on the same day.');
}
$managerAllResult = $service->deleteInPeriod('', '', 'spielplus', $actors['manager'], true);
if ($managerAllResult['affected'] !== 1
    || (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() !== 1) {
    throw new RuntimeException('Managers may delete all imported games without deleting manual appointments.');
}
$create('2040-01-01', $actors['admin']);
$create('2041-01-01', $actors['trainer']);
$newSpielplus = $create('2043-01-01', $actors['admin']);
$pdo->prepare('UPDATE booking_occurrences SET is_spielplus_import = 1 WHERE id = ?')
    ->execute([$newSpielplus['occurrence_id']]);
$result = $service->deleteInPeriod('', '', 'all', $actors['manager'], true);
if ($result['affected'] !== 4 || $result['deleted'] !== 4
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
