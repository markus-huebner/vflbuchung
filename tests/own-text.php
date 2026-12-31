<?php
declare(strict_types=1);

use App\BookingService;
use App\Config;
use App\Database;
use App\DatabaseSetup;
use App\Mailer;
use App\TeamService;

require getcwd() . '/www/vendor/autoload.php';

$config = Config::fromEnvironment('/dev/null', '/dev/null');
if (!preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME'))) {
    throw new RuntimeException('Run only against an isolated vflbuchung_test_* database.');
}
$pdo = Database::connect($config);
(new DatabaseSetup($pdo))->initialize(false);
$pdo->exec("INSERT INTO users (username, name, role, status) VALUES ('trainer', 'Trainer', 'trainer', 'active'), ('admin', 'Admin', 'admin', 'active')");
$trainerId = (int) $pdo->query("SELECT id FROM users WHERE username = 'trainer'")->fetchColumn();
$adminId = (int) $pdo->query("SELECT id FROM users WHERE username = 'admin'")->fetchColumn();
$trainer = ['id' => $trainerId, 'role' => 'trainer'];
$admin = ['id' => $adminId, 'role' => 'admin'];
$teams = new TeamService($pdo);
$firstId = $teams->save(null, 'U19', true, [$trainerId]);
$otherId = $teams->save(null, 'U15', true, [$trainerId]);
$unassignedId = $teams->save(null, 'U13', true, []);
$booking = new BookingService($pdo, new Mailer($config), $config);
$resource = $pdo->prepare(
    "SELECT r.id FROM resources r JOIN resource_categories c ON c.id = r.category_id
     WHERE c.code = :type AND r.is_active = 1 LIMIT 1"
);
$resource->execute(['type' => 'pitch']);
$pitchId = (int) $resource->fetchColumn();
$resource->execute(['type' => 'bus']);
$busId = (int) $resource->fetchColumn();

$input = [
    'event_type' => 'match', 'resource_mode' => 'pitch', 'resource_ids' => [$pitchId],
    'team_id' => (string) $firstId, 'title' => 'Alt – Hinweis', 'opponent' => 'Altgegner',
    'game_start_time' => '10:30', 'starts_at' => '2030-01-01T10:00',
    'ends_at' => '2030-01-01T11:30', 'frequency' => 'none',
];
$match = $booking->create($input, $trainer);
$booking->approve($booking->pendingSeriesAssignmentIds($match['occurrence_id'], $admin), $admin);
$text = [
    'structured_text' => '1', 'event_type' => 'match',
    'combined_title' => 'Neuer Hinweis', 'title' => 'Neuer Hinweis',
    'original_opponent' => 'Altgegner', 'private_notes' => 'Neue Notiz',
    'original_title' => 'Alt – Hinweis', 'original_team_name' => 'U19', 'original_private_notes' => '', 'scope' => 'one',
];
foreach ([
    ['team_id' => (string) $otherId, 'team_name' => 'U15'],
    ['opponent' => 'Neuer Gegner'],
] as $invalid) {
    try {
        $booking->editOwnText($match['occurrence_id'], array_replace($text, $invalid), $trainer);
        throw new LogicException('A trainer changed team or opponent through the text editor.');
    } catch (RuntimeException $exception) {
        if (!str_contains($exception->getMessage(), 'Änderungsanfrage')) throw $exception;
    }
}
$staleOpponent = array_replace($text, ['original_opponent' => 'Veraltet']);
try {
    $booking->editOwnText($match['occurrence_id'], $staleOpponent, $trainer);
    throw new LogicException('A stale opponent snapshot was accepted.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'inzwischen geändert')) throw $exception;
}
$booking->editOwnText($match['occurrence_id'], $text, $trainer);
$query = $pdo->prepare('SELECT team_name, title, opponent, private_notes FROM booking_occurrences WHERE id = ?');
$query->execute([$match['occurrence_id']]);
$updated = $query->fetch();
if ($updated['team_name'] !== 'U19' || $updated['title'] !== 'Neuer Hinweis'
    || $updated['opponent'] !== 'Altgegner' || $updated['private_notes'] !== 'Neue Notiz') {
    throw new RuntimeException('Text edits must preserve the team and opponent.');
}
$teams->setActive($firstId, false);
$booking->editOwnText($match['occurrence_id'], array_replace($text, [
    'title' => '', 'combined_title' => '',
    'original_title' => 'Neuer Hinweis', 'original_private_notes' => 'Neue Notiz',
]), $trainer);
$query->execute([$match['occurrence_id']]);
if (($updated = $query->fetch())['team_name'] !== 'U19' || $updated['title'] !== '') {
    throw new RuntimeException('Text edits must retain an existing inactive team.');
}
$teams->setActive($firstId, true);

$bus = $booking->create(array_replace($input, [
    'event_type' => 'bus', 'resource_mode' => 'bus', 'resource_ids' => [$busId],
    'title' => 'Fahrt zum Spiel',
]), $trainer);
$booking->approve($booking->pendingSeriesAssignmentIds($bus['occurrence_id'], $admin), $admin);
$busText = [
    'structured_text' => '1', 'combined_title' => 'Fahrt – Auswärts',
    'title' => 'Fahrt – Auswärts', 'private_notes' => '', 'original_title' => 'Fahrt zum Spiel',
    'original_team_name' => 'U19', 'original_private_notes' => '', 'scope' => 'one',
];
try {
    $booking->editOwnText($bus['occurrence_id'], array_replace($busText, ['title' => '', 'combined_title' => '']), $trainer);
    throw new LogicException('An empty vehicle purpose was accepted.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Fahrtzweck')) throw $exception;
}
$booking->editOwnText($bus['occurrence_id'], $busText, $trainer);
$query->execute([$bus['occurrence_id']]);
$updated = $query->fetch();
if ($updated['team_name'] !== 'U19' || $updated['title'] !== 'Fahrt – Auswärts') {
    throw new RuntimeException('Vehicle text edits must save the team and purpose separately.');
}
echo "Structured text edit checks passed.\n";
