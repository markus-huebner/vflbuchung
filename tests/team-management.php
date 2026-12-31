<?php
declare(strict_types=1);

use App\BookingService;
use App\Config;
use App\Database;
use App\DatabaseSetup;
use App\Mailer;
use App\TeamService;
use App\UserService;
use App\Views;

require getcwd() . '/www/vendor/autoload.php';

$config = Config::fromEnvironment('/dev/null', '/dev/null');
if (!preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME'))) {
    throw new RuntimeException('Run only against an isolated vflbuchung_test_* database.');
}
$pdo = Database::connect($config);
$setup = new DatabaseSetup($pdo);
$setup->initialize(false);
$pdo->exec("INSERT INTO teams (name) VALUES ('Migrationsteam')");
$pdo->exec('ALTER TABLE teams DROP COLUMN spielplus_matches, DROP COLUMN official_referee');
$pdo->exec("DELETE FROM schema_migrations WHERE migration = '20261230_01_team_match_settings.php'");
$setup->migrate();
$migratedTeam = $pdo->query("SELECT spielplus_matches, official_referee FROM teams WHERE name = 'Migrationsteam'")->fetch();
if ((int) $migratedTeam['spielplus_matches'] !== 0 || (int) $migratedTeam['official_referee'] !== 0) {
    throw new RuntimeException('Existing teams must retain their data and receive disabled match settings.');
}
$pdo->exec("DELETE FROM teams WHERE name = 'Migrationsteam'");
$pdo->exec("INSERT INTO users (username, name, team_name, role, status) VALUES ('trainer', 'Trainer', 'U19', 'trainer', 'active')");
$userId = (int) $pdo->lastInsertId();
$pdo->exec("DELETE FROM app_settings WHERE setting_key = 'teams_migrated'");
$setup->applyLegacySchemaMigration();
$service = new TeamService($pdo);
$first = $service->forUser($userId);
if (count($first) !== 1 || $first[0]['name'] !== 'U19') {
    throw new RuntimeException('Existing team names must be migrated.');
}
$firstId = (int) $first[0]['id'];
$createdId = $service->save(null, 'U17', true, [$userId], true, false);
$createdTeam = array_values(array_filter($service->managementOverview(), static fn(array $team): bool => (int) $team['id'] === $createdId))[0];
if ((int) $createdTeam['spielplus_matches'] !== 1 || (int) $createdTeam['official_referee'] !== 0) {
    throw new RuntimeException('Team creation must persist both independent match settings.');
}
$service->save($createdId, 'U17', true, [$userId], false, true);
$createdTeam = array_values(array_filter($service->managementOverview(), static fn(array $team): bool => (int) $team['id'] === $createdId))[0];
if ((int) $createdTeam['spielplus_matches'] !== 0 || (int) $createdTeam['official_referee'] !== 1) {
    throw new RuntimeException('Editing a team must update both independent match settings.');
}
$teamOverview = Views::teams([$createdTeam], [], [], 'csrf');
if (!str_contains($teamOverview, '<th scope="col">Spiele in SpielPlus</th>')
    || !str_contains($teamOverview, '<th scope="col">Schiedsrichter ansetzen</th>')
    || !str_contains($teamOverview, 'name="teams[' . $createdId . '][spielplus_matches]"')
    || !str_contains($teamOverview, 'name="teams[' . $createdId . '][official_referee]" data-team-field="official_referee" value="1" form="teams-table-form" checked')
    || !str_contains($teamOverview, 'name="teams[new-0][name]"')
    || str_contains($teamOverview, 'data-team-create')
    || substr_count($teamOverview, 'justify-content-end') !== 2
    || substr_count($teamOverview, 'data-teams-save disabled>Speichern</button>') !== 2
    || !str_contains($teamOverview, '>Personen zuordnen</button>')
    || !str_contains($teamOverview, 'action="/?action=team-users-save"')) {
    throw new RuntimeException('The team overview must show and pass both settings to the editor.');
}
$headings = '<th scope="col">Name</th><th scope="col">Spiele in SpielPlus</th>'
    . '<th scope="col">Schiedsrichter ansetzen</th><th scope="col">Status</th>'
    . '<th scope="col">Zugeordnete Personen</th>';
if (!str_contains($teamOverview, $headings)) {
    throw new RuntimeException('Inline-editable team fields must be the first four columns.');
}
$restored = Views::teams([$createdTeam], [], [], 'csrf', '', [], '', [
    $createdId => ['name' => 'Ungespeichert', 'is_active' => '0',
        'spielplus_matches' => true, 'official_referee' => false],
    'new-2' => ['name' => 'Neu', 'is_active' => '1',
        'spielplus_matches' => false, 'official_referee' => false],
    'new-4' => ['name' => 'Zweite neue', 'is_active' => '0',
        'spielplus_matches' => true, 'official_referee' => false],
]);
if (!str_contains($restored, 'value="Ungespeichert"') || !str_contains($restored, 'value="0" selected>Deaktiviert')
    || !str_contains($restored, 'name="teams[' . $createdId . '][spielplus_matches]" data-team-field="spielplus_matches" value="1" form="teams-table-form" checked')
    || !str_contains($restored, 'value="Neu"')
    || !str_contains($restored, 'value="Zweite neue"')
    || !str_contains($restored, 'name="teams[new-2][name]"')
    || substr_count($restored, 'data-teams-save>Speichern</button>') !== 2) {
    throw new RuntimeException('An invalid inline submission must retain the entered values.');
}
$assigned = $service->forUser($userId);
if (count($assigned) !== 2) {
    throw new RuntimeException('A user must be assignable from multiple teams.');
}
$secondId = (int) array_values(array_filter(
    $assigned,
    static fn(array $team): bool => $team['name'] === 'U17'
))[0]['id'];
if ($createdId !== $secondId) {
    throw new RuntimeException('Saving a team must return its ID after committing.');
}
$orderedIds = array_map('intval', array_column($service->all(true), 'id'));
$orderedIds = array_merge(
    [$secondId],
    array_values(array_filter($orderedIds, static fn(int $id): bool => $id !== $secondId))
);
$service->reorder($orderedIds);
if ((int) $service->all(true)[0]['id'] !== $secondId || (int) $service->forUser($userId)[0]['id'] !== $secondId) {
    throw new RuntimeException('Team ordering must be saved and used in team lists.');
}
$service->setUserTeams($userId, [$firstId]);
$setup->applyLegacySchemaMigration();
if (count($service->forUser($userId)) !== 1) {
    throw new RuntimeException('Migration must not restore removed assignments.');
}
try {
    $pdo->beginTransaction();
    $service->setUserTeams($userId, [$firstId, 999999]);
    throw new LogicException('An invalid team was accepted.');
} catch (RuntimeException $exception) {
    $pdo->rollBack();
}
if (count($service->forUser($userId)) !== 1) {
    throw new RuntimeException('Invalid assignments must not remove existing assignments.');
}
$service->setUserTeams($userId, [$firstId, $secondId]);
$service->setActive($secondId, false);
if (count($service->forUser($userId)) !== 2) {
    throw new RuntimeException('Changing status must preserve assignments.');
}
$service->setActive($secondId, true);
$html = Views::profile(['name' => 'Trainer', 'teams' => $service->all(true),
    'assigned_teams' => $service->forUser($userId)], 'csrf');
if (substr_count($html, 'name="team_ids[]"') !== 2
    || preg_match_all('/name="team_ids\[\]" value="\d+" id="[^"]+" checked/', $html) !== 2) {
    throw new RuntimeException('Profile must show all assigned teams.');
}
$booking = new BookingService($pdo, new Mailer($config), $config);
$resourceId = (int) $pdo->query(
    "SELECT r.id FROM resources r JOIN resource_categories c ON c.id = r.category_id
     WHERE c.code = 'pitch' AND r.is_active = 1 LIMIT 1"
)->fetchColumn();
$bookingInput = [
    'event_type' => 'training', 'resource_mode' => 'pitch', 'resource_ids' => [$resourceId],
    'title' => 'Training', 'starts_at' => '2030-01-01T10:00', 'ends_at' => '2030-01-01T11:30',
    'frequency' => 'none',
];
try {
    $booking->create($bookingInput, ['id' => $userId, 'role' => 'trainer']);
    throw new LogicException('A team selection must be required when multiple teams are assigned.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Mannschaften')) {
        throw $exception;
    }
}
$result = $booking->create($bookingInput + ['team_id' => $secondId], ['id' => $userId, 'role' => 'trainer']);
$query = $pdo->prepare('SELECT team_name FROM booking_occurrences WHERE id = ?');
$query->execute([$result['occurrence_id']]);
if ($query->fetchColumn() !== 'U17') {
    throw new RuntimeException('The selected team must be stored with the booking.');
}
$tournamentInput = array_replace($bookingInput, ['event_type' => 'turnier']);
try {
    $booking->create($tournamentInput, ['id' => $userId, 'role' => 'trainer']);
    throw new LogicException('A tournament request without a team was accepted.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Mannschaften')) {
        throw $exception;
    }
}
$tournament = $booking->create($tournamentInput + ['team_id' => (string) $firstId], ['id' => $userId, 'role' => 'trainer']);
$query->execute([$tournament['occurrence_id']]);
if ($query->fetchColumn() !== 'U19') {
    throw new RuntimeException('Tournament requests must store their required team.');
}
$service->delete($secondId);
if (count($service->forUser($userId)) !== 1) {
    throw new RuntimeException('Deleting a team must remove its assignments.');
}
$result = $booking->create($bookingInput, ['id' => $userId, 'role' => 'trainer']);
$query->execute([$result['occurrence_id']]);
if ($query->fetchColumn() !== 'U19') {
    throw new RuntimeException('A single assigned team must be selected automatically.');
}
try {
    $booking->create($bookingInput + ['team_id' => 'invalid'], ['id' => $userId, 'role' => 'trainer']);
    throw new LogicException('An invalid team selection was accepted.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Mannschaften')) {
        throw $exception;
    }
}
$matchInput = array_replace($bookingInput, [
    'event_type' => 'match', 'team_id' => $firstId, 'title' => '',
    'opponent' => 'Gegner', 'game_start_time' => '10:30',
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 2,
]);
foreach (['', " \u{00a0} "] as $missingOpponent) {
    $withoutOpponent = $booking->create(array_replace($matchInput, ['opponent' => $missingOpponent]), ['id' => $userId, 'role' => 'trainer']);
    $opponentQuery = $pdo->prepare('SELECT opponent FROM booking_occurrences WHERE id = ?');
    $opponentQuery->execute([$withoutOpponent['occurrence_id']]);
    if ($opponentQuery->fetchColumn() !== null) {
        throw new RuntimeException('An empty opponent must be stored as null.');
    }
}
$match = $booking->create($matchInput, ['id' => $userId, 'role' => 'trainer']);
$matchQuery = $pdo->prepare('SELECT id, team_name, opponent, title FROM booking_occurrences WHERE group_id = ? ORDER BY occurrence_no');
$matchQuery->execute([$match['group_id']]);
$matchRows = $matchQuery->fetchAll();
if (count($matchRows) !== 2 || $matchRows[0]['team_name'] !== 'U19'
    || $matchRows[0]['opponent'] !== 'Gegner' || $matchRows[0]['title'] !== ''
    || $matchRows[1]['opponent'] !== 'Gegner') {
    throw new RuntimeException('Each match occurrence must store team, opponent and optional note separately.');
}
$events = $booking->events('2030-01-01', '2030-01-03', 'pitch', false);
$matchEvents = array_values(array_filter($events, static fn(array $event): bool => (int) $event['group_id'] === $match['group_id']));
if (count($matchEvents) !== 2 || $matchEvents[0]['display_title'] !== 'Gegner') {
    throw new RuntimeException('The calendar must show the opponent even when the note is empty.');
}
$teamListing = $booking->teamAppointments(['id' => $userId], 1, 10);
$listedOccurrences = array_map('intval', array_column($teamListing['items'], 'occurrence_id'));
if (count(array_intersect(array_column($matchRows, 'id'), $listedOccurrences)) !== 2
    || count(array_filter($teamListing['items'], static fn(array $item): bool => $item['appointment_status'] !== 'pending')) !== 0) {
    throw new RuntimeException('Team appointments must include each pending request occurrence for assigned teams.');
}
$teamDashboard = Views::dashboard(
    ['id' => $userId, 'role' => 'trainer'], [], 'csrf', '', true, false, 1, 0, 1, 10,
    '/', [], $service->forUser($userId), $teamListing['items'], $teamListing['page'],
    $teamListing['total'], $teamListing['page_count'], $teamListing['page_size'], 'teams'
);
if (!str_contains($teamDashboard, 'Termine meiner Mannschaften')
    || !str_contains($teamDashboard, 'dashboard_view=requests')
    || !str_contains($teamDashboard, 'Gegner')
    || !str_contains($teamDashboard, $teamListing['items'][0]['type_name'] . ' / U19')) {
    throw new RuntimeException('The team dashboard must show team appointments and a way back to requests.');
}
$requestsWithTeams = Views::dashboard(
    ['id' => $userId, 'role' => 'trainer'], [], 'csrf', '', true, false, 1, 0, 1, 10,
    '/', [], $service->forUser($userId)
);
if (!str_contains($requestsWithTeams, 'dashboard_view=teams')) {
    throw new RuntimeException('Users with assigned teams must be able to switch from requests to team appointments.');
}
$requestDashboardWithoutTeams = Views::dashboard(['id' => $userId, 'role' => 'trainer'], [], 'csrf');
if (str_contains($requestDashboardWithoutTeams, 'Mannschaftstermine')) {
    throw new RuntimeException('The team appointment view must be hidden when no teams are assigned.');
}
$details = $booking->editablePendingRequest($match['occurrence_id'], ['id' => $userId, 'role' => 'trainer']);
$edit = array_replace($details, [
    'starts_at' => '2030-01-01T10:00', 'ends_at' => '2030-01-01T11:30',
    'game_start_time' => '10:30', 'frequency' => 'daily', 'interval' => 1,
    'limit_type' => 'count', 'count' => 2, 'scope' => 'all',
    'team_id' => (string) $firstId, 'team_name' => 'Manipuliert',
    'title' => 'Zusatz', 'opponent' => 'Neuer Gegner',
]);
$booking->editPendingRequest($match['occurrence_id'], $edit, ['id' => $userId, 'role' => 'trainer'], false);
$matchQuery->execute([$match['group_id']]);
foreach ($matchQuery->fetchAll() as $row) {
    if ($row['team_name'] !== 'U19' || $row['opponent'] !== 'Neuer Gegner' || $row['title'] !== 'Zusatz') {
        throw new RuntimeException('Editing a series must retain distinct team, opponent and note values.');
    }
}
$events = $booking->events('2030-01-01', '2030-01-03', 'pitch', false);
$matchEvents = array_values(array_filter($events, static fn(array $event): bool => (int) $event['group_id'] === $match['group_id']));
if ($matchEvents[0]['display_title'] !== 'Neuer Gegner – Zusatz') {
    throw new RuntimeException('The calendar must show the opponent and note together.');
}
$pdo->exec("INSERT INTO users (username, name, role, status) VALUES ('admin', 'Admin', 'admin', 'active')");
$admin = ['id' => (int) $pdo->lastInsertId(), 'role' => 'admin'];
$service->save(null, 'U15', true, [$userId]);
$otherId = (int) array_values(array_filter($service->all(), static fn(array $team): bool => $team['name'] === 'U15'))[0]['id'];
$service->save(null, 'U13', true, []);
$unassignedId = (int) array_values(array_filter($service->all(), static fn(array $team): bool => $team['name'] === 'U13'))[0]['id'];
$unassignedBooking = $booking->create(array_replace($bookingInput, [
    'team_id' => $unassignedId,
    'starts_at' => '2030-01-07T10:00',
    'ends_at' => '2030-01-07T11:30',
]), $admin);
$teamListing = $booking->teamAppointments(['id' => $userId], 1, 50);
if (in_array((int) $unassignedBooking['occurrence_id'], array_map('intval', array_column($teamListing['items'], 'occurrence_id')), true)) {
    throw new RuntimeException('Appointments for teams not assigned to the user must not be listed.');
}
try {
    $booking->editPendingRequest($match['occurrence_id'], array_replace($edit, ['team_id' => (string) $unassignedId]), ['id' => $userId, 'role' => 'trainer'], false);
    throw new LogicException('An unassigned team was accepted.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Mannschaften')) throw $exception;
}
$booking->editPendingRequest($match['occurrence_id'], array_replace($edit, ['team_id' => (string) $otherId]), ['id' => $userId, 'role' => 'trainer'], false);
$details = $booking->editablePendingRequest($match['occurrence_id'], ['id' => $userId, 'role' => 'trainer']);
if ($details['team_name'] !== 'U15') {
    throw new RuntimeException('Editing a request must save the selected team, not a supplied name.');
}
$booking->editPendingRequest($match['occurrence_id'], $edit, ['id' => $userId, 'role' => 'trainer'], false);
$staff = $booking->create(array_replace($bookingInput, [
    'team_id' => $firstId, 'title' => '',
]), $admin);
$teamListing = $booking->teamAppointments(['id' => $userId], 1, 10);
$staffAppointment = array_values(array_filter(
    $teamListing['items'],
    static fn(array $item): bool => (int) $item['occurrence_id'] === (int) $staff['occurrence_id']
));
if (count($staffAppointment) !== 1 || $staffAppointment[0]['appointment_status'] !== 'confirmed') {
    throw new RuntimeException('Team appointments must also include confirmed bookings made by staff.');
}
$query->execute([$staff['occurrence_id']]);
if ($query->fetchColumn() !== 'U19') {
    throw new RuntimeException('Staff must be able to select an active team.');
}
try {
    $booking->create(array_replace($bookingInput, ['team_id' => '', 'title' => '']), $admin);
    throw new LogicException('An empty note without a team was accepted.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Mannschaft oder einen Hinweis')) throw $exception;
}
$assignmentIds = $booking->pendingSeriesAssignmentIds($match['occurrence_id'], $admin);
$booking->approve($assignmentIds, $admin);
$booking->editOwnText($match['occurrence_id'], [
    'combined_title' => 'U19 – Zusatz', 'private_notes' => 'Interne Notiz',
    'original_title' => 'Zusatz', 'original_team_name' => 'U19', 'original_private_notes' => '',
    'scope' => 'one',
], ['id' => $userId, 'role' => 'trainer']);
$matchQuery->execute([$match['group_id']]);
if ($matchQuery->fetch()['opponent'] !== 'Neuer Gegner') {
    throw new RuntimeException('Editing a trainer note must not change the opponent.');
}
$details = $booking->editableOccurrence($match['occurrence_id'], $admin, 'all');
$edit = array_replace($details, [
    'starts_at' => '2030-01-01T10:00', 'ends_at' => '2030-01-01T11:30',
    'game_start_time' => '10:30', 'frequency' => 'daily', 'interval' => 1,
    'limit_type' => 'count', 'count' => 3, 'scope' => 'all',
]);
$booking->editOccurrence($match['occurrence_id'], $edit, $admin);
$matchQuery->execute([$match['group_id']]);
$rebuilt = $matchQuery->fetchAll();
if (count($rebuilt) !== 3 || count(array_filter(
    $rebuilt, static fn(array $row): bool => $row['opponent'] === 'Neuer Gegner'
)) !== 3) {
    throw new RuntimeException('Rebuilding a series must retain the opponent on existing and new occurrences.');
}
$trainer = ['id' => $userId, 'role' => 'trainer'];
$details = $booking->editableOccurrence($match['occurrence_id'], $trainer, 'one');
$proposal = array_replace($details, $details['recurrence_rule'] ?? [], [
    'starts_at' => '2030-01-01T10:00', 'ends_at' => '2030-01-01T11:45',
    'game_start_time' => '10:30', 'scope' => 'one', 'count' => 1,
    'combined_title' => 'U19 – Zusatz', 'original_title' => 'Zusatz',
    'original_team_name' => 'U19', 'original_private_notes' => 'Interne Notiz',
    'private_notes' => 'Interne Notiz', 'cabin_ids' => [],
]);
unset($proposal['opponent']);
$booking->requestConfirmedChange($match['occurrence_id'], $proposal, $trainer);
$changes = $booking->changeRequests($admin);
if (count($changes) !== 1 || $changes[0]['opponent'] !== 'Neuer Gegner') {
    throw new RuntimeException('Change requests must display the original opponent.');
}
$booking->decideConfirmedChange((int) $changes[0]['id'], $admin, true, '', $changes[0]['version']);
$details = $booking->editableOccurrence($match['occurrence_id'], $admin);
if ($details['opponent'] !== 'Neuer Gegner' || $details['title'] !== 'Zusatz') {
    throw new RuntimeException('Approving a trainer change must preserve opponent and note.');
}
$trainerDetails = $booking->editableOccurrence($match['occurrence_id'], $trainer, 'one');
$textChange = array_replace($trainerDetails, $trainerDetails['recurrence_rule'] ?? [], [
    'starts_at' => '2030-01-01T10:00', 'ends_at' => '2030-01-01T11:45',
    'game_start_time' => '10:30', 'scope' => 'one', 'count' => 1,
    'team_id' => (string) $otherId, 'team_name' => 'Manipuliert',
    'combined_title' => 'Hinweis – mit Trenner', 'title' => 'Hinweis – mit Trenner',
    'opponent' => '', 'structured_text' => '1',
    'original_title' => 'Zusatz', 'original_team_name' => 'U19',
    'original_opponent' => 'Neuer Gegner', 'original_private_notes' => 'Interne Notiz',
    'private_notes' => 'Interne Notiz', 'cabin_ids' => [],
]);
try {
    $booking->requestConfirmedChange(
        $match['occurrence_id'], array_replace($textChange, ['change_snapshot' => 'veraltet']), $trainer
    );
    throw new LogicException('A stale booking state was accepted.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'inzwischen geändert')) throw $exception;
}
$booking->requestConfirmedChange($match['occurrence_id'], $textChange, $trainer);
$details = $booking->editableOccurrence($match['occurrence_id'], $admin);
if ($details['team_name'] !== 'U19' || $details['opponent'] !== 'Neuer Gegner'
    || $details['title'] !== 'Hinweis – mit Trenner') {
    throw new RuntimeException('Team and opponent changes by a trainer must wait for approval, the note applies directly.');
}
$changes = $booking->changeRequests($admin);
$booking->decideConfirmedChange((int) $changes[0]['id'], $admin, true, '', $changes[0]['version']);
$details = $booking->editableOccurrence($match['occurrence_id'], $admin);
if ($details['team_name'] !== 'U15' || $details['opponent'] !== null || $details['title'] !== 'Hinweis – mit Trenner') {
    throw new RuntimeException('Approval must apply the new team and clear the optional opponent without splitting the note.');
}
$service->setActive($otherId, false);
$details = $booking->editableOccurrence($match['occurrence_id'], $admin);
$booking->editOccurrence($match['occurrence_id'], array_replace($details, [
    'team_id' => 'existing', 'team_name' => 'Manipuliert',
    'starts_at' => '2030-01-01T10:00', 'ends_at' => '2030-01-01T11:45',
    'game_start_time' => '10:30', 'frequency' => 'none', 'scope' => 'one',
]), $admin);
$details = $booking->editableOccurrence($match['occurrence_id'], $admin);
if ($details['team_name'] !== 'U15' || $details['opponent'] !== null) {
    throw new RuntimeException('Editing must preserve an inactive existing team and an empty opponent.');
}
$staffMatch = $booking->create(array_replace($matchInput, [
    'frequency' => 'none', 'title' => '', 'team_id' => (string) $firstId,
]), $admin);
$staffDetails = $booking->editableOccurrence($staffMatch['occurrence_id'], $admin);
$booking->editOccurrence($staffMatch['occurrence_id'], array_replace($staffDetails, [
    'team_id' => (string) $firstId, 'opponent' => '', 'title' => '',
    'starts_at' => '2030-01-01T10:00', 'ends_at' => '2030-01-01T11:30',
    'game_start_time' => '10:30', 'frequency' => 'none', 'scope' => 'one',
]), $admin);
$staffDetails = $booking->editableOccurrence($staffMatch['occurrence_id'], $admin);
if ($staffDetails['team_name'] !== 'U19' || $staffDetails['opponent'] !== null || $staffDetails['title'] !== '') {
    throw new RuntimeException('Staff must be able to remove the opponent without losing the selected team.');
}
$legacy = $booking->create(array_replace($matchInput, [
    'title' => 'Altgegner / alter Hinweis', 'frequency' => 'none',
]), $admin);
$pdo->prepare('UPDATE booking_occurrences SET opponent = NULL WHERE id = ?')->execute([$legacy['occurrence_id']]);
$details = $booking->editableOccurrence($legacy['occurrence_id'], $admin);
$booking->editOccurrence($legacy['occurrence_id'], array_replace($details, [
    'starts_at' => '2030-01-01T10:00', 'ends_at' => '2030-01-01T11:30',
    'game_start_time' => '10:30', 'frequency' => 'none', 'scope' => 'one',
]), $admin);
$details = $booking->editableOccurrence($legacy['occurrence_id'], $admin);
if ($details['opponent'] !== null || $details['title'] !== 'Altgegner / alter Hinweis') {
    throw new RuntimeException('Editing a legacy match must not split or alter its existing title.');
}
$html = Views::calendar([
    'role' => 'admin', 'teams' => $service->all(), 'assigned_teams' => [],
], 'csrf', []);
if (!str_contains($html, 'name="team_id"') || !str_contains($html, 'name="opponent"')
    || !str_contains($html, 'for="event-title">Hinweis</label>')) {
    throw new RuntimeException('The booking dialog must expose separate team, opponent and note fields.');
}
$users = new UserService($pdo, new Mailer($config), $config);
$users->register('new@example.test', 'newuser', 'New User', '', [$firstId]);
$requests = $users->registrations();
if (count($requests) !== 1 || $requests[0]['team_name'] !== 'U19') {
    throw new RuntimeException('Registration must preserve selected teams.');
}
echo "Team management checks passed.\n";
