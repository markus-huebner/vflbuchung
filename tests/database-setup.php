<?php
declare(strict_types=1);

use App\AuthService;
use App\BookingTypeService;
use App\Application;
use App\Config;
use App\Database;
use App\DatabaseSetup;
use App\Security;
use App\SetupWizard;
use App\UserService;
use App\Mailer;

require dirname(__DIR__) . '/www/vendor/autoload.php';

$config = Config::fromEnvironment();
if ($config->get('DB_NAME') !== 'vflbuchung_setup_test') {
    throw new RuntimeException('Run this test only against the isolated vflbuchung_setup_test database.');
}

$pdo = Database::connect($config);
$setup = new DatabaseSetup($pdo);
$scenario = $argv[1] ?? '';
if ($scenario !== '') {
    Security::startSession();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['_csrf' => Security::csrfToken()];
    if ($scenario === '--wizard-database') {
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $key) {
            $_POST[$key] = $config->get($key);
        }
        $_GET = ['action' => 'database-connection-verify'];
        register_shutdown_function(static function (): void {
            echo json_encode([
                'database_verified' => $_SESSION['_setup_database_verified'] ?? false,
                'configuration_verified' => $_SESSION['_database_connection_verified'] ?? false,
                'mail_tested' => isset($_SESSION['_database_connection_mail_recipient']),
            ], JSON_THROW_ON_ERROR);
            session_destroy();
        });
        (new SetupWizard($config, null, true))->run();
        throw new RuntimeException('The first database step did not redirect to mail configuration.');
    }
    if ($scenario === '--database-migrate') {
        $auth = new AuthService($pdo);
        if (!$auth->authenticate('setup-admin', 'SetupTestPassword123!')) {
            throw new RuntimeException('The migration scenario could not authenticate as the setup administrator.');
        }
        $_POST['_csrf'] = Security::csrfToken();
        $_GET = ['action' => 'database-migrate'];
        $application = new Application($config, $pdo);
        $pendingBefore = $setup->migrationStatus()['pending_count'];
        register_shutdown_function(static function () use ($setup, $pendingBefore): void {
            echo json_encode([
                'pending_before' => $pendingBefore,
                'pending_after' => $setup->migrationStatus()['pending_count'],
                'flash_type' => $_SESSION['_flash']['type'] ?? null,
                'flash_message' => $_SESSION['_flash']['message'] ?? null,
            ], JSON_THROW_ON_ERROR);
            session_destroy();
        });
        (new ReflectionMethod(Application::class, 'handleAction'))->invoke($application, 'database-migrate');
        throw new RuntimeException('The database migration action did not redirect.');
    }
    if (!in_array($scenario, ['--create-admin', '--create-admin-without-email'], true)) {
        throw new RuntimeException('Unknown isolated setup test scenario.');
    }
    $_POST += [
        'username' => 'setup-admin',
        'name' => 'Setup Admin',
        'password' => 'SetupTestPassword123!',
        'password_confirmation' => 'SetupTestPassword123!',
        'schema_action' => 'keep',
        'seed_example_bookings' => '1',
    ];
    if ($scenario === '--create-admin') {
        $_POST['email'] = ' Setup-Admin@Example.Test ';
    }
    register_shutdown_function(static function () use ($pdo): void {
        echo json_encode([
            'admin_count' => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn(),
            'logged_in' => isset($_SESSION['user_id']),
            'booking_count' => (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn(),
            'flash_type' => $_SESSION['_flash']['type'] ?? null,
        ], JSON_THROW_ON_ERROR);
        session_destroy();
    });
    (new ReflectionMethod(Application::class, 'handleAction'))->invoke(new Application($config, $pdo), 'setup');
    throw new RuntimeException('Successful administrator creation did not redirect.');
}

$runScenario = static function (string $scenario): array {
    $process = proc_open([PHP_BINARY, __FILE__, $scenario], [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the isolated setup scenario.');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Isolated setup scenario failed: ' . $errors . $output);
    }
    return json_decode((string) $output, true, 512, JSON_THROW_ON_ERROR);
};
$connectionResult = $runScenario('--wizard-database');
if ($connectionResult !== ['database_verified' => true, 'configuration_verified' => false, 'mail_tested' => false]) {
    throw new RuntimeException('The database connection must be verified before any mail configuration is required.');
}

Security::startSession();
$_POST = [
    '_csrf' => Security::csrfToken(),
    'email' => 'setup-admin@example.test',
    'username' => 'setup-admin',
    'name' => 'Setup Admin',
    'password' => 'SetupTestPassword123!',
    'schema_action' => 'keep',
];
$application = new Application($config, $pdo);
$setupAction = new ReflectionMethod(Application::class, 'handleAction');
foreach ([null, 'DifferentPassword123!', 'setuptestpassword123!', 'SetupTestPassword123! '] as $confirmation) {
    $_POST['password_confirmation'] = $confirmation;
    try {
        $setupAction->invoke($application, 'setup');
        throw new LogicException('A missing or mismatched administrator password confirmation was accepted.');
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() !== 'Die beiden Passwörter stimmen nicht überein.') {
            throw $exception;
        }
    }
    if ($setup->status()['existing_table_count'] !== 0) {
        throw new RuntimeException('Mismatched passwords must be rejected before creating application tables.');
    }
}
$_POST['password_confirmation'] = 'SetupTestPassword123!';
$_POST['email'] = 'invalid-email';
try {
    $setupAction->invoke($application, 'setup');
    throw new LogicException('An invalid optional administrator email was accepted.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'gültige E-Mail-Adresse')) {
        throw $exception;
    }
}
if ($setup->status()['existing_table_count'] !== 0) {
    throw new RuntimeException('An invalid email must be rejected before creating application tables.');
}
$_POST['email'] = 'setup-admin@example.test';
$setup->initialize(false);

$status = $setup->status();
if (!$status['schema_complete']) {
    throw new RuntimeException('The setup did not create the complete application schema.');
}
$migrationStatus = $setup->migrationStatus();
$migrationCount = count(glob(getcwd() . '/www/database/migrations/*.php'));
if ($migrationCount < 1 || $migrationStatus['applied_count'] !== $migrationCount || $migrationStatus['pending_count'] !== 0) {
    throw new RuntimeException('A new installation must record its versioned schema migration.');
}
$migrationView = App\Views::databaseMigrations([
    'applied_count' => 0,
    'pending' => ['20261220_01_legacy_schema.php'],
], 'csrf-test');
if (!str_contains($migrationView, 'action=database-migrate')
    || !str_contains($migrationView, '20261220_01_legacy_schema.php')
    || !str_contains($migrationView, 'name="_csrf"')) {
    throw new RuntimeException('The administrator migration page must show pending migrations and submit a CSRF token.');
}
$resourceRows = $pdo->query(
    "SELECT c.code, r.name, r.sort_order, r.is_active, r.is_standard_cabin
     FROM resources r JOIN resource_categories c ON c.id = r.category_id
     ORDER BY c.sort_order, r.sort_order, r.name"
)->fetchAll();
$expectedResources = [];
foreach ([
    'pitch' => ['Platz 1 Süd', 'Platz 1 Nord', 'Platz 2', 'Platz 3', 'Platz 4 Ost (5vs5)', 'Platz 4 West (7vs7)', 'Platz 5'],
    'bus' => ['Vereinsbus'],
    'cabin' => ['Kabine 1', 'Kabine 2', 'Kabine 3', 'Kabine 4', 'Kabine 5', 'Kabine 6',
        'SZ Kabine 1', 'SZ Kabine 2', 'SZ Kabine 3', 'SZ Kabine 4', 'SZ Kabine 5', 'SZ Kabine 6'],
] as $type => $names) {
    foreach ($names as $order => $name) {
        $expectedResources[] = [$type, $name, $order, 1, $type === 'cabin' && $order >= 6 ? 0 : 1];
    }
}
$actualResources = array_map(static fn(array $row): array => [
    $row['code'], $row['name'], (int) $row['sort_order'], (int) $row['is_active'], (int) $row['is_standard_cabin'],
], $resourceRows);
if ($actualResources !== $expectedResources) {
    throw new RuntimeException('New installations must use the current resource names, order, and cabin flags.');
}
$expectedTypes = [
    ['training', 'Training', 'green-light', 10, 1, 1],
    ['match', 'Spiel', 'blue-medium', 20, 1, 1],
    ['turnier', 'Turnier', 'red-medium', 30, 1, 1],
    ['external', 'Extern', 'orange-light', 40, 1, 0],
];
$normalizeType = static fn(array $row): array => [
    $row['code'], $row['name'], $row['color'], (int) $row['sort_order'],
    (int) $row['is_active'], (int) $row['trainer_requestable'],
];
$actualTypes = array_map($normalizeType, $pdo->query(
    'SELECT code, name, color, sort_order, is_active, trainer_requestable FROM booking_types ORDER BY sort_order, name'
)->fetchAll());
if ($actualTypes !== $expectedTypes || array_map($normalizeType, BookingTypeService::defaults()) !== $expectedTypes) {
    throw new RuntimeException('New booking types and fallback defaults must match the current settings and requested order.');
}
$pdo->exec("ALTER TABLE users CHANGE COLUMN name first_name VARCHAR(120) NOT NULL,
    ADD COLUMN last_name VARCHAR(120) NOT NULL DEFAULT '', DROP COLUMN is_initial_admin");
$pdo->exec("ALTER TABLE registration_requests CHANGE COLUMN name first_name VARCHAR(120) NOT NULL,
    ADD COLUMN last_name VARCHAR(120) NOT NULL DEFAULT ''");
$legacyFirst = str_repeat('A', 120);
$legacyLast = str_repeat('B', 120);
$pdo->prepare("INSERT INTO users (username, first_name, last_name, role, status)
    VALUES ('legacy-name', ?, ?, 'trainer', 'active')")->execute([$legacyFirst, $legacyLast]);
$pdo->exec("INSERT INTO registration_requests (username, email, first_name, last_name, requested_role)
    VALUES ('legacy-registration', 'legacy@example.test', 'Anna', 'Beispiel', 'trainer')");
$setup->applyLegacySchemaMigration();
$setup->applyLegacySchemaMigration();
$legacyUser = $pdo->query("SELECT name, is_initial_admin FROM users WHERE username = 'legacy-name'")->fetch();
if ($legacyUser['name'] !== $legacyFirst . ' ' . $legacyLast || (int) $legacyUser['is_initial_admin'] !== 0
    || $pdo->query("SELECT name FROM registration_requests WHERE username = 'legacy-registration'")->fetchColumn() !== 'Anna Beispiel') {
    throw new RuntimeException('Existing users and pending registrations must retain their combined names and remain visible.');
}
$pdo->exec("DELETE FROM users WHERE username = 'legacy-name'");
$pdo->exec("DELETE FROM registration_requests WHERE username = 'legacy-registration'");
$pdo->exec("INSERT INTO booking_types (code, name, color, sort_order, is_active, trainer_requestable)
    VALUES ('custom-turnier', 'Turnier', 'purple', 77, 0, 0)");
$pdo->exec('INSERT INTO booking_groups () VALUES ()');
$tournamentGroup = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO booking_occurrences (group_id, occurrence_no, event_type, title, starts_at, ends_at, status)
    VALUES ($tournamentGroup, 0, 'custom-turnier', 'Turnier A', '2041-01-03 10:00:00', '2041-01-03 11:00:00', 'confirmed'),
           ($tournamentGroup, 1, 'custom-turnier', 'Turnier B', '2041-01-04 10:00:00', '2041-01-04 11:00:00', 'pending')");
$setup->applyLegacySchemaMigration();
if ((int) $pdo->query("SELECT COUNT(*) FROM booking_types WHERE code IN ('custom-turnier', 'turnier')")->fetchColumn() !== 2
    || (int) $pdo->query("SELECT COUNT(*) FROM booking_occurrences WHERE group_id = $tournamentGroup AND event_type = 'custom-turnier'")->fetchColumn() !== 2) {
    throw new RuntimeException('Schema migration must preserve both booking types and their bookings.');
}
$pdo->exec("DELETE FROM booking_types WHERE code = 'turnier'");
$setup->applyLegacySchemaMigration();
$legacyType = $pdo->query(
    "SELECT code, name, color, sort_order, is_active, trainer_requestable FROM booking_types WHERE code = 'custom-turnier'"
)->fetch();
if ($legacyType === false || $normalizeType($legacyType) !== ['custom-turnier', 'Turnier', 'purple', 77, 0, 0]
    || (int) $pdo->query("SELECT COUNT(*) FROM booking_occurrences WHERE group_id = $tournamentGroup AND event_type = 'custom-turnier'")->fetchColumn() !== 2
    || (int) $pdo->query("SELECT COUNT(*) FROM booking_types WHERE code = 'turnier'")->fetchColumn() !== 0) {
    throw new RuntimeException('Schema migration must leave the former tournament code and its bookings unchanged.');
}
$pdo->exec("DELETE FROM booking_types WHERE code = 'custom-turnier'");
$pdo->exec("DELETE FROM booking_groups WHERE id = $tournamentGroup");
$pdo->exec("INSERT INTO booking_types (code, name, color, sort_order, is_active, trainer_requestable)
    VALUES ('turnier', 'Turnier', 'red-medium', 30, 1, 1)");
foreach (['source_key', 'destination', 'purpose', 'driver_name'] as $column) {
    if ($pdo->query("SHOW COLUMNS FROM booking_occurrences LIKE '$column'")->fetch() !== false) {
        throw new RuntimeException("The removed column $column must not exist in new installations.");
    }
}
$setupPage = App\Views::setup('csrf-test', '', $status, true);
if (!str_contains($setupPage, 'id="setup-recreate"')
    || !str_contains($setupPage, 'setup-confirm-recreate')
    || !str_contains($setupPage, 'name="seed_example_bookings" value="1"')
    || preg_match('/<input[^>]*name="seed_example_bookings"[^>]*checked/', $setupPage) === 1
    || !str_contains($setupPage, 'Das aktuelle Datenbankschema wurde erkannt')
    || str_contains($setupPage, 'Setup-Schlüssel')) {
    throw new RuntimeException('A current database must offer an explicit rebuild without a setup-key prompt.');
}
if (!str_contains($setupPage, 'Schritt 3 von 3: Erstes Administratorkonto')
    || !str_contains($setupPage, 'name="password_confirmation"')) {
    throw new RuntimeException('Administrator setup must be the third step and require password confirmation.');
}
if (preg_match('/<input[^>]*id="setup-email"[^>]*>/', $setupPage, $emailInput) !== 1
    || str_contains($emailInput[0], 'required')
    || !str_contains($setupPage, 'E-Mail (optional)')) {
    throw new RuntimeException('The first administrator email field must be optional.');
}
foreach (['password', 'password_confirmation'] as $field) {
    if (preg_match('/<input[^>]*name="' . $field . '"[^>]*>/', $setupPage, $input) !== 1
        || !str_contains($input[0], 'type="password"')
        || !str_contains($input[0], 'autocomplete="new-password"')
        || !str_contains($input[0], 'required')
        || str_contains($input[0], 'value=')) {
        throw new RuntimeException('Both administrator password fields must be required and must not echo a password.');
    }
}
$pdo->exec(
    "INSERT INTO users (username, name, role, status)
     VALUES ('password-mismatch-retain-test', 'Setup', 'trainer', 'active')"
);
$_POST['schema_action'] = 'recreate';
$_POST['confirm_recreate'] = '1';
$_POST['password_confirmation'] = 'DifferentPassword123!';
try {
    $setupAction->invoke($application, 'setup');
    throw new LogicException('Mismatched passwords were accepted for a schema rebuild.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() !== 'Die beiden Passwörter stimmen nicht überein.') {
        throw $exception;
    }
}
if ((int) $pdo->query("SELECT COUNT(*) FROM users WHERE username = 'password-mismatch-retain-test'")->fetchColumn() !== 1) {
    throw new RuntimeException('Mismatched passwords must be rejected before deleting existing data.');
}
$adminResult = $runScenario('--create-admin-without-email');
if ($adminResult !== ['admin_count' => 1, 'logged_in' => true, 'booking_count' => 437, 'flash_type' => 'info']) {
    throw new RuntimeException('The setup must create the first administrator and import the explicitly selected examples.');
}
$pdo->exec('DELETE FROM schema_migrations');
$migrationResult = $runScenario('--database-migrate');
if ($migrationResult['pending_before'] !== count(glob(dirname(__DIR__) . '/www/database/migrations/*.php'))
    || $migrationResult['pending_after'] !== 0
    || $migrationResult['flash_type'] !== 'info'
    || !str_contains($migrationResult['flash_message'], 'ausstehende Datenbankmigration')) {
    throw new RuntimeException('An administrator must be able to run pending migrations from the database page.');
}
if ((int) $pdo->query("SELECT is_initial_admin FROM users WHERE username = 'setup-admin'")->fetchColumn() !== 1
    || (int) $pdo->query("SELECT COUNT(*) FROM users WHERE username = 'setup-admin' AND is_initial_admin = 0")->fetchColumn() !== 0) {
    throw new RuntimeException('The first setup administrator must be marked for exclusion from user management.');
}
if ($pdo->query("SELECT email FROM users WHERE username = 'setup-admin'")->fetchColumn() !== null) {
    throw new RuntimeException('An omitted administrator email must be stored as NULL.');
}
$userService = new UserService($pdo, new Mailer($config), $config);
if (in_array('setup-admin', array_column($userService->all(), 'username'), true)
    || !in_array('password-mismatch-retain-test', array_column($userService->all(), 'username'), true)) {
    throw new RuntimeException('Only the setup administrator must be hidden in user management.');
}
$auth = new AuthService($pdo);
if (!$auth->authenticate('setup-admin', 'SetupTestPassword123!')
    || ($auth->currentUser()['name'] ?? null) !== 'Setup Admin') {
    throw new RuntimeException('The hidden setup administrator must still be able to sign in.');
}
$adminId = (int) $auth->currentUser()['id'];
$userService->updateOwnProfile($adminId, 'setup-admin@example.test', 'Setup Admin Updated', 'U17');
if (($auth->currentUser()['name'] ?? null) !== 'Setup Admin Updated'
    || ($auth->currentUser()['team_name'] ?? null) !== 'U17') {
    throw new RuntimeException('The hidden setup administrator must be able to edit their own profile.');
}
session_destroy();

$pdo->exec("UPDATE resources SET name = 'Individueller Platz' WHERE name = 'Platz 4 Ost (5vs5)'");
$pdo->exec("DELETE FROM resources WHERE name = 'SZ Kabine 6'");
$pdo->exec("DELETE FROM booking_types WHERE code = 'turnier'");
$preservedResources = $pdo->query('SELECT * FROM resources ORDER BY id')->fetchAll();
$preservedTypes = $pdo->query('SELECT * FROM booking_types ORDER BY code')->fetchAll();
$setup->initialize(false);
if ($pdo->query('SELECT * FROM resources ORDER BY id')->fetchAll() !== $preservedResources
    || $pdo->query('SELECT * FROM booking_types ORDER BY code')->fetchAll() !== $preservedTypes) {
    throw new RuntimeException('Keeping an existing installation must not add or modify resources or booking types.');
}

$pdo->exec("INSERT INTO booking_groups (created_by) SELECT id FROM users WHERE role = 'admin' LIMIT 1");
$groupId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO booking_occurrences (group_id, event_type, title, private_notes, starts_at, ends_at, status)
    VALUES ($groupId, 'match', 'Migration booking', 'Retained note', '2026-11-02 12:00', '2026-11-02 13:00', 'confirmed')");
$occurrenceId = (int) $pdo->lastInsertId();
$beforeMigration = $pdo->query("SELECT * FROM booking_occurrences WHERE id = $occurrenceId")->fetch();
$pdo->exec('ALTER TABLE booking_occurrences
    DROP COLUMN game_start_time,
    ADD COLUMN source_key VARCHAR(180) NULL,
    ADD UNIQUE KEY uq_booking_occurrences_source_key (source_key),
    ADD COLUMN destination VARCHAR(180) NULL,
    ADD COLUMN purpose VARCHAR(180) NULL,
    ADD COLUMN driver_name VARCHAR(120) NULL');
$pdo->exec("UPDATE booking_occurrences SET source_key = 'legacy-example', destination = 'Destination',
    purpose = 'Purpose', driver_name = 'Driver' WHERE id = $occurrenceId");
$setup->applyLegacySchemaMigration();
$setup->applyLegacySchemaMigration();
foreach (['source_key', 'destination', 'purpose', 'driver_name'] as $column) {
    if ($pdo->query("SHOW COLUMNS FROM booking_occurrences LIKE '$column'")->fetch() !== false) {
        throw new RuntimeException("Migration did not remove $column.");
    }
}
$migratedGameStart = $pdo->query("SELECT game_start_time FROM booking_occurrences WHERE id = $occurrenceId")->fetchColumn();
if ($migratedGameStart !== '12:00:00') {
    throw new RuntimeException('The migration must initialize existing game start times from their booking starts.');
}
$afterMigration = $pdo->query("SELECT * FROM booking_occurrences WHERE id = $occurrenceId")->fetch();
unset($beforeMigration['updated_at'], $afterMigration['updated_at']);
unset($beforeMigration['game_start_time'], $afterMigration['game_start_time']);
if ($beforeMigration !== $afterMigration) {
    throw new RuntimeException('Removing legacy fields must preserve bookings and internal notes.');
}

$pdo->exec("UPDATE booking_types SET name = 'Training angepasst', color = 'purple' WHERE code = 'training'");
$pdo->exec("UPDATE booking_types SET name = 'Externe Belegung' WHERE code = 'external'");
$pdo->exec('ALTER TABLE booking_types DROP COLUMN trainer_requestable');
$pdo->exec('DELETE FROM schema_migrations');
$setup->initialize(false);
$migratedTraining = $pdo->query(
    "SELECT name, color, trainer_requestable FROM booking_types WHERE code = 'training'"
)->fetch();
$migratedExternalPermission = $pdo->query(
    "SELECT trainer_requestable FROM booking_types WHERE code = 'external'"
)->fetchColumn();
$migratedExternalName = $pdo->query(
    "SELECT name FROM booking_types WHERE code = 'external'"
)->fetchColumn();
if ($migratedTraining['name'] !== 'Training angepasst'
    || $migratedTraining['color'] !== 'purple'
    || (int) $migratedTraining['trainer_requestable'] !== 1
    || (int) $migratedExternalPermission !== 0
    || $migratedExternalName !== 'Externe Belegung') {
    throw new RuntimeException('The schema migration must preserve booking types and apply compatible trainer defaults.');
}
$setup->initialize(false);
if ($pdo->query("SELECT name FROM booking_types WHERE code = 'external'")->fetchColumn() !== 'Externe Belegung') {
    throw new RuntimeException('The booking type migration must not overwrite a later custom name.');
}

$bookingTypeService = new BookingTypeService($pdo);
$loadedTraining = array_values(array_filter(
    $bookingTypeService->all(),
    static fn(array $type): bool => $type['code'] === 'training'
))[0];
if (!isset(BookingTypeService::palette()[$loadedTraining['color']])) {
    throw new RuntimeException('Legacy booking colors must resolve to a color from the new palette.');
}
$restrictedTypeCode = $bookingTypeService->save('Nur für Admins', 'red', null, false);
$setup->initialize(false);
$restrictedTypePermission = $pdo->prepare(
    'SELECT trainer_requestable FROM booking_types WHERE code = :code'
);
$restrictedTypePermission->execute(['code' => $restrictedTypeCode]);
if ((int) $restrictedTypePermission->fetchColumn() !== 0) {
    throw new RuntimeException('The setup must preserve custom trainer permissions.');
}

$pdo->exec(
    "INSERT INTO users (username, name, role, status)
     VALUES ('setup-retain-test', 'Setup', 'trainer', 'active')"
);
$setup->initialize(false);
$retainedUserCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM users WHERE username = 'setup-retain-test'"
)->fetchColumn();
if ($retainedUserCount !== 1) {
    throw new RuntimeException('The keep operation did not preserve existing user data.');
}

$setup->initialize(true);
$resetUserCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$resourceCount = (int) $pdo->query('SELECT COUNT(*) FROM resources')->fetchColumn();
$defaultTrainerPermissions = array_map('intval', $pdo->query(
    "SELECT code, trainer_requestable FROM booking_types ORDER BY code"
)->fetchAll(PDO::FETCH_KEY_PAIR));
if ($resetUserCount !== 0
    || $resourceCount === 0
    || !$setup->status()['schema_complete']
    || $defaultTrainerPermissions !== ['external' => 0, 'match' => 1, 'training' => 1, 'turnier' => 1]) {
    throw new RuntimeException('The recreate operation did not reset and rebuild the application schema.');
}

$adminResult = $runScenario('--create-admin');
if ($adminResult !== ['admin_count' => 1, 'logged_in' => true, 'booking_count' => 437, 'flash_type' => 'info']
    || $pdo->query("SELECT email FROM users WHERE username = 'setup-admin'")->fetchColumn() !== 'setup-admin@example.test') {
    throw new RuntimeException('Setup with an email must still normalize the address and sign in the administrator.');
}

echo "Database setup test passed.\n";
