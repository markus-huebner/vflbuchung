<?php
declare(strict_types=1);

require dirname(__DIR__) . '/www/app/Security.php';
require dirname(__DIR__) . '/www/app/Views.php';

use App\Views;

function checkTeamView(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$teams = [
    ['id' => 1, 'name' => 'U19 <A>', 'is_active' => 1],
    ['id' => 2, 'name' => 'U17', 'is_active' => 0],
];
$users = [
    ['id' => 10, 'name' => 'Anna & Ben', 'username' => 'anna'],
    ['id' => 11, 'name' => 'Clara', 'username' => 'clara'],
];
$assignments = [
    ['team_id' => 1, 'id' => 10, 'name' => 'Anna & Ben'],
    ['team_id' => 1, 'id' => 11, 'name' => 'Clara'],
];
$html = Views::teams($teams, $users, $assignments, 'csrf-token');
checkTeamView(str_contains($html, '<table class="table align-middle mb-0 resource-management-table">'), 'The team list must use the responsive resource table.');
checkTeamView(str_contains($html, 'id="team-order-status"') && str_contains($html, 'data-resource-order-group="teams" data-csrf-token="csrf-token"')
    && str_contains($html, 'data-resource-id="1"') && str_contains($html, 'aria-label="Mannschaft verschieben: U19 &lt;A&gt;"'),
    'The team list must expose the accessible ordering controls.');
checkTeamView(str_contains($html, 'U19 &lt;A&gt;') && str_contains($html, 'Anna &amp; Ben, Clara'), 'Team and assigned person names must be shown and escaped.');
checkTeamView(str_contains($html, 'data-team-user-ids="[10,11]"') && str_contains($html, 'data-team-user-ids="[]"'), 'Edit actions must preserve each team’s assignments.');
checkTeamView(substr_count($html, 'data-team-edit') === 2 && substr_count($html, 'data-team-delete') === 2, 'The edit and delete buttons must be present on each team.');
checkTeamView(substr_count($html, '>Personen zuordnen</button>') === 2 && substr_count($html, '>Löschen</button>') === 3, 'Each team must have action buttons and a delete confirmation.');
checkTeamView(str_contains($html, 'value="0" selected>Deaktiviert') && str_contains($html, 'value="1" selected>Aktiv'), 'Both active states must be shown in the status selectors.');
checkTeamView(str_contains($html, 'id="team-edit-dialog"') && str_contains($html, 'id="team-delete-dialog"'), 'Editing and deleting must use dialogs.');
checkTeamView(str_contains($html, 'Bestehende Buchungen bleiben erhalten.'), 'The delete dialog must explain that bookings remain.');
checkTeamView(str_contains(Views::teams([], [], [], 'csrf-token'), 'Es sind noch keine Mannschaften angelegt.'), 'The empty list must have a message.');
$create = Views::teams([], $users, [], 'csrf-token', 'create');
checkTeamView(str_contains($create, 'id="team-create-dialog"') && str_contains($create, 'data-open-on-load')
    && str_contains($create, 'name="user_ids[]"'), 'Creation must use a dialog and allow assigning people.');
checkTeamView(str_contains($create, 'name="continue" value="1">Anlegen &amp; weitere</button>')
    && str_contains($create, '>Anlegen und schließen</button>'),
    'Team creation must offer a quick continue action and a separate close action.');
checkTeamView(str_contains($create, 'name="is_active" value="1" checked'), 'New teams must default to active.');
checkTeamView(substr_count($create, 'data-team-user-picker') === 2
    && substr_count($create, 'data-team-user-search') === 2
    && substr_count($create, 'data-team-user-selected-only') === 2, 'Both dialogs need searchable assignment pickers.');
$restore = Views::teams([], $users, [], 'csrf-token', 'create', [
    'id' => '', 'name' => 'U19 <A>', 'is_active' => false, 'user_ids' => ['11'],
], 'Name bereits vergeben');
checkTeamView(str_contains($restore, 'value="U19 &lt;A&gt;"') && str_contains($restore, 'id="team-create-user-11" checked')
    && str_contains($restore, 'Name bereits vergeben'), 'Failed creation must retain the name, assignments and error.');
$many = array_map(static fn(int $id): array => ['team_id' => 1, 'id' => $id, 'name' => 'Person ' . $id], range(1, 50));
checkTeamView(str_contains(Views::teams($teams, $users, $many, 'csrf-token'), 'Person 1, Person 2, Person 3 und 47 weitere'),
    'Large assignments must not overwhelm the table.');
foreach (['admin', 'manager', 'trainer'] as $role) {
    $layout = Views::layout('Test', '', ['name' => 'Test', 'role' => $role], 'csrf-token', 'https://example.test');
    checkTeamView(substr_count($layout, 'href="/?page=teams"') === (in_array($role, ['admin', 'manager'], true) ? 1 : 0),
        'Only admins and managers must see team management in the settings menu.');
    checkTeamView(substr_count($layout, 'href="/?page=users"') === ($role === 'admin' ? 1 : 0),
        'User administration must remain visible only to admins.');
}

echo "Team view checks passed.\n";
