<?php
declare(strict_types=1);

use App\Application;
use App\Config;
use App\Database;
use App\Security;

require getcwd() . '/www/vendor/autoload.php';

function expectTeamPermission(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$config = Config::fromEnvironment('/dev/null', '/dev/null');
expectTeamPermission((bool) preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME')),
    'A dedicated test database is required.');
$pdo = Database::connect($config);

if (($argv[1] ?? '') === '--route') {
    $input = json_decode((string) getenv('TEAM_ROUTE'), true, 512, JSON_THROW_ON_ERROR);
    Security::startSession();
    $_SESSION['user_id'] = $input['user_id'];
    $query = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
    $query->execute([$input['user_id']]);
    $_SESSION['_auth_password_hash'] = $query->fetchColumn();
    $_SERVER['REQUEST_METHOD'] = $input['method'];
    $isApi = str_starts_with($input['target'], 'api:');
    $_GET = [
        $input['method'] === 'POST' ? ($isApi ? 'api' : 'action') : 'page'
            => $isApi ? substr($input['target'], 4) : $input['target'],
    ];
    $_POST = array_merge($input['data'], ['_csrf' => Security::csrfToken()]);
    ob_start();
    register_shutdown_function(static function (): void {
        echo json_encode([
            'html' => (string) ob_get_clean(),
            'status' => http_response_code(),
            'flash' => $_SESSION['_flash'] ?? null,
            'inline_input' => $_SESSION['_team_inline_input'] ?? null,
        ], JSON_THROW_ON_ERROR);
        session_destroy();
    });
    (new Application($config, $pdo))->run();
    exit;
}

$ids = [];
foreach (['admin', 'manager', 'trainer'] as $role) {
    $statement = $pdo->prepare("INSERT INTO users (username, name, password_hash, role, status) VALUES (?, ?, ?, ?, 'active')");
    $statement->execute([$role, ucfirst($role), password_hash('test-password', PASSWORD_DEFAULT), $role]);
    $ids[$role] = (int) $pdo->lastInsertId();
}
$route = static function (string $method, string $target, int $userId, array $data = []): array {
    $process = proc_open([PHP_BINARY, __FILE__, '--route'], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, null, array_merge(getenv(), ['TEAM_ROUTE' => json_encode([
        'method' => $method, 'target' => $target, 'user_id' => $userId, 'data' => $data,
    ], JSON_THROW_ON_ERROR)]));
    expectTeamPermission(is_resource($process), 'Could not start the route test.');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expectTeamPermission(proc_close($process) === 0, 'Route test failed: ' . $error);
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
};

foreach (['admin', 'manager'] as $role) {
    $page = $route('GET', 'teams', $ids[$role]);
    expectTeamPermission(str_contains($page['html'], '<h1 class="h3 mb-0">Mannschaften</h1>'),
        'Staff must be able to open team management.');
}
expectTeamPermission($route('GET', 'teams', $ids['trainer'])['status'] === 403
    && $route('GET', 'users', $ids['manager'])['status'] === 403,
    'Trainers must not access teams and managers must not gain user administration.');
$created = $route('POST', 'team-save', $ids['manager'], [
    'name' => 'Manager Testteam', 'is_active' => '1', 'user_ids' => [(string) $ids['trainer']],
]);
expectTeamPermission(($created['flash']['type'] ?? '') === 'success', 'Managers must be able to create a team.');
$teamIds = array_map('strval', array_column(
    $pdo->query('SELECT id FROM teams ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC),
    'id'
));
$reordered = $route('POST', 'api:team-reorder', $ids['manager'], ['team_ids' => array_reverse($teamIds)]);
$reorderedBody = json_decode($reordered['html'], true);
expectTeamPermission(
    is_array($reorderedBody) && ($reorderedBody['success'] ?? false) === true,
    'Managers must be able to reorder teams.'
);
$forbiddenOrder = $route('POST', 'api:team-reorder', $ids['trainer'], ['team_ids' => $teamIds]);
$forbiddenBody = json_decode($forbiddenOrder['html'], true);
expectTeamPermission(($forbiddenOrder['status'] ?? 0) === 400
    && is_array($forbiddenBody) && str_contains($forbiddenBody['error'] ?? '', 'Rechte'),
    'Trainers must not reorder teams.');
$teamId = (string) $pdo->query("SELECT id FROM teams WHERE name = 'Manager Testteam'")->fetchColumn();
$assigned = $pdo->prepare('SELECT COUNT(*) FROM user_teams WHERE team_id = ? AND user_id = ?');
$assigned->execute([$teamId, $ids['trainer']]);
expectTeamPermission($teamId !== '' && (int) $assigned->fetchColumn() === 1, 'The assigned person must be saved.');
$inlineEdit = $route('POST', 'teams-table-save', $ids['manager'], [
    'teams' => [$teamId => ['name' => 'Inline geändert', 'is_active' => '0',
        'spielplus_matches' => '1', 'official_referee' => '1', 'user_ids' => []]],
]);
$assigned->execute([$teamId, $ids['trainer']]);
$inlineState = $pdo->query('SELECT name, is_active, spielplus_matches, official_referee FROM teams WHERE id = ' . (int) $teamId)->fetch();
expectTeamPermission(($inlineEdit['flash']['type'] ?? '') === 'success'
    && $inlineState['name'] === 'Inline geändert' && (int) $inlineState['is_active'] === 0
    && (int) $inlineState['spielplus_matches'] === 1 && (int) $inlineState['official_referee'] === 1
    && (int) $assigned->fetchColumn() === 1,
    'Inline editing must save all fields without changing assigned people.');
$editUsers = $route('POST', 'team-users-save', $ids['manager'], [
    'id' => $teamId, 'user_ids' => [], 'name' => 'Manipuliert', 'is_active' => '1',
    'spielplus_matches' => '0', 'official_referee' => '0',
]);
$assigned->execute([$teamId, $ids['trainer']]);
$unchanged = $pdo->query('SELECT name, is_active, spielplus_matches, official_referee FROM teams WHERE id = ' . (int) $teamId)->fetch();
expectTeamPermission(($editUsers['flash']['type'] ?? '') === 'success' && (int) $assigned->fetchColumn() === 0
    && $unchanged === $inlineState,
    'Editing assigned people must not overwrite team fields, even if they are posted.');
$editUsers = $route('POST', 'team-users-save', $ids['manager'], [
    'id' => $teamId, 'user_ids' => [(string) $ids['trainer']],
]);
expectTeamPermission(($editUsers['flash']['type'] ?? '') === 'success',
    'Managers must be able to assign people to a team.');
$invalidUsers = $route('POST', 'team-users-save', $ids['manager'], [
    'id' => $teamId, 'user_ids' => ['99999999'],
]);
$assigned->execute([$teamId, $ids['trainer']]);
expectTeamPermission(($invalidUsers['flash']['type'] ?? '') === 'danger' && (int) $assigned->fetchColumn() === 1,
    'Invalid person assignments must not remove existing assignments.');
$inlineCreate = $route('POST', 'teams-table-save', $ids['manager'], [
    'teams' => ['new-0' => ['name' => 'Inline neu', 'is_active' => '1', 'official_referee' => '1']],
]);
$inlineNew = $pdo->query("SELECT id, spielplus_matches, official_referee FROM teams WHERE name = 'Inline neu'")->fetch();
expectTeamPermission(($inlineCreate['flash']['type'] ?? '') === 'success' && $inlineNew !== false
    && (int) $inlineNew['spielplus_matches'] === 0 && (int) $inlineNew['official_referee'] === 1,
    'Inline creation must save a new team and its settings.');
$secondId = (string) $inlineNew['id'];
$bulk = $route('POST', 'teams-table-save', $ids['manager'], [
    'teams' => [
        $teamId => ['name' => 'Gemeinsam geändert', 'is_active' => '0'],
        $secondId => ['name' => 'Zweite geändert', 'is_active' => '1'],
        'new-0' => ['name' => 'Gemeinsam neu', 'is_active' => '1'],
        'new-1' => ['name' => 'Weitere neue', 'is_active' => '0', 'spielplus_matches' => '1'],
    ],
]);
$assigned->execute([$teamId, $ids['trainer']]);
expectTeamPermission(($bulk['flash']['type'] ?? '') === 'success'
    && (int) $pdo->query("SELECT COUNT(*) FROM teams WHERE name IN ('Gemeinsam geändert', 'Zweite geändert', 'Gemeinsam neu', 'Weitere neue')")->fetchColumn() === 4
    && (int) $pdo->query("SELECT spielplus_matches FROM teams WHERE name = 'Weitere neue'")->fetchColumn() === 1
    && (int) $assigned->fetchColumn() === 1,
    'One table save must update multiple teams and create a new team.');
$duplicate = $route('POST', 'teams-table-save', $ids['manager'], [
    'teams' => [
        $teamId => ['name' => 'Nicht speichern', 'is_active' => '1'],
        'new-0' => ['name' => 'Gemeinsam neu', 'is_active' => '1'],
        'new-1' => ['name' => 'Auch nicht speichern', 'is_active' => '1'],
    ],
]);
expectTeamPermission(($duplicate['flash']['type'] ?? '') === 'danger'
    && $pdo->query('SELECT name FROM teams WHERE id = ' . (int) $teamId)->fetchColumn() === 'Gemeinsam geändert'
    && ($duplicate['inline_input'][$teamId]['name'] ?? '') === 'Nicht speichern'
    && ($duplicate['inline_input']['new-0']['name'] ?? '') === 'Gemeinsam neu'
    && ($duplicate['inline_input']['new-1']['name'] ?? '') === 'Auch nicht speichern'
    && (int) $pdo->query("SELECT COUNT(*) FROM teams WHERE name = 'Auch nicht speichern'")->fetchColumn() === 0,
    'Duplicate names must reject and roll back all changes.');
$edited = $route('POST', 'team-save', $ids['manager'], [
    'id' => $teamId, 'name' => 'Manager Testteam geändert', 'is_active' => '1', 'user_ids' => [],
]);
$assigned->execute([$teamId, $ids['trainer']]);
expectTeamPermission(($edited['flash']['type'] ?? '') === 'success' && (int) $assigned->fetchColumn() === 0,
    'Managers must be able to edit teams and remove assignments.');
foreach ([
    ['team-save', ['id' => $teamId, 'name' => 'Unberechtigt', 'is_active' => '1']],
    ['teams-table-save', ['teams' => [$teamId => ['name' => 'Unberechtigt', 'is_active' => '0']]]],
    ['team-users-save', ['id' => $teamId, 'user_ids' => []]],
    ['team-active', ['id' => $teamId, 'active' => '0']],
    ['team-delete', ['id' => $teamId]],
] as [$action, $data]) {
    $forbidden = $route('POST', $action, $ids['trainer'], $data);
    expectTeamPermission(($forbidden['flash']['type'] ?? '') === 'danger', 'Trainers must not change teams.');
}
$state = $pdo->query('SELECT name, is_active FROM teams WHERE id = ' . (int) $teamId)->fetch();
expectTeamPermission($state !== false && $state['name'] === 'Manager Testteam geändert' && (int) $state['is_active'] === 1,
    'Unauthorized requests must not change or delete teams.');
foreach (['0', '1'] as $active) {
    $result = $route('POST', 'team-active', $ids['manager'], ['id' => $teamId, 'active' => $active]);
    $state = $pdo->query('SELECT is_active FROM teams WHERE id = ' . (int) $teamId)->fetchColumn();
    expectTeamPermission(($result['flash']['type'] ?? '') === 'success' && (string) $state === $active,
        'Managers must be able to deactivate and reactivate teams.');
}
$deleted = $route('POST', 'team-delete', $ids['manager'], ['id' => $teamId]);
expectTeamPermission(($deleted['flash']['type'] ?? '') === 'success'
    && $pdo->query('SELECT id FROM teams WHERE id = ' . (int) $teamId)->fetchColumn() === false,
    'Managers must be able to delete teams.');
echo "Team permission checks passed.\n";
