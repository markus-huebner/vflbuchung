<?php
declare(strict_types=1);

use App\BookingService;
use App\Config;
use App\Database;
use App\Mailer;
use App\SpielplusImport;
use App\Views;

require getcwd() . '/www/vendor/autoload.php';

function checkTeamImport(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$config = Config::fromEnvironment('/dev/null', '/dev/null');
checkTeamImport((bool) preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME')), 'A dedicated test database is required.');
$pdo = Database::connect($config);
$pdo->exec("INSERT INTO users (username, name, role, status) VALUES ('importer', 'Import', 'manager', 'active')");
$actor = ['id' => (int) $pdo->lastInsertId(), 'role' => 'manager'];
$pdo->exec("INSERT INTO resources (category_id, name) SELECT id, 'Platz 1' FROM resource_categories WHERE code = 'pitch'");
$pitch = (string) $pdo->lastInsertId();
$pdo->exec("INSERT INTO resources (category_id, name) SELECT id, 'Platz 2' FROM resource_categories WHERE code = 'pitch'");
$pitch2 = (string) $pdo->lastInsertId();
$pdo->exec("INSERT INTO teams (name, is_active) VALUES ('E1', 1), ('E2', 1), ('Inaktiv', 0)");
$teams = (new App\TeamService($pdo))->all(true);
$ids = array_column($teams, 'id', 'name');
$e1 = (string) $ids['E1'];
$e2 = (string) $ids['E2'];
$inactive = (string) $ids['Inaktiv'];
$importer = new SpielplusImport($pdo, new BookingService($pdo, new Mailer($config), $config));
$header = "Mannschaftsart\tSpielstätte\tOrt\tSpieldatum\tUhrzeit\tSpielkennung\tHeimmannschaft\tGastmannschaft\n";
$rows = SpielplusImport::parse($header
    . "E-Junioren\tSportzentrum\tKaufering\t03.10.2026\t18:00\t1\tSpielPlus Heim\tGast\n"
    . "Herren\tSportzentrum\tKaufering\t04.10.2026\t18:00\t2\tAnderer Verein\tGegner\n");
$key = SpielplusImport::teamKey('SpielPlus Heim', 'E-Junioren');
$otherKey = SpielplusImport::teamKey('Anderer Verein', 'Herren');
$nameKey = 'sp_name_' . substr($key, strlen('sp_pair_'));
$pdo->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$nameKey, 'Bisheriger Name']);
checkTeamImport($importer->mappings($rows)[$key]['internal_name'] === 'Bisheriger Name', 'Legacy names must remain readable.');
$legacyRows = SpielplusImport::parse($header
    . "Frauen\tSportzentrum\tKaufering\t01.10.2026\t18:00\t4\tAltverein\tGast\n");
$legacyKey = SpielplusImport::teamKey('Altverein', 'Frauen');
$pdo->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)')
    ->execute(['sp_name_' . substr($legacyKey, strlen('sp_pair_')), 'Alter Freitext']);
try {
    $importer->import($legacyRows, [$legacyKey => [$pitch]], $actor, ['0']);
    throw new RuntimeException('A legacy name must not replace a team assignment.');
} catch (RuntimeException $exception) {
    checkTeamImport(str_contains($exception->getMessage(), 'aktive Vereinsmannschaft'), 'A legacy name must not permit an unassigned import.');
}
checkTeamImport($importer->mappings($legacyRows)[$legacyKey]['internal_name'] === 'Alter Freitext',
    'Rejecting an import must preserve the legacy name.');

foreach (['0', '-1', '01', '999999', $inactive, ['id' => $e1], null] as $invalid) {
    try {
        $importer->saveMapping($rows, $key, [$pitch], '30', '75', $invalid);
        throw new RuntimeException('Invalid team was accepted.');
    } catch (RuntimeException $exception) {
        checkTeamImport(str_contains($exception->getMessage(), 'gültige aktive Mannschaft'), 'Invalid team IDs must be rejected.');
    }
}
$preview = $importer->saveMapping($rows, $key, [$pitch], '30', '75', $e1);
checkTeamImport($preview[0]['title'] === 'E1 / Gast', 'The preview must display the selected team and opponent.');
$mapping = $importer->mappings($rows);
checkTeamImport($mapping[$key]['team_id'] === $e1 && $mapping[$key]['internal_name'] === 'E1'
    && $mapping[$key]['legacy_name'] === 'Bisheriger Name', 'The team ID and legacy name must persist independently.');
$html = Views::spielplusImport('csrf', $rows, $mapping, [], null, null, (new App\TeamService($pdo))->all());
checkTeamImport(str_contains($html, '<option value="' . $e1 . '" selected>E1</option>')
    && str_contains($html, '<td data-spielplus-internal-label>E1</td>')
    && str_contains($html, 'Keine Zuordnung') && !str_contains($html, '>Inaktiv</option>')
    && str_contains($html, 'data-spielplus-new-team-name')
    && str_contains($html, 'data-spielplus-create-dialog')
    && str_contains($html, 'data-spielplus-create-team')
    && str_contains($html, 'Warm-Up (Min.)')
    && str_contains($html, 'Spieldauer inkl. Pausen (Min.)')
    && str_contains($html, 'Gesamtdauer (Min.)')
    && str_contains($html, 'data-spielplus-total readonly value="105"'),
    'Only active teams must be selectable and the dialog must offer creating a team.');
$importer->saveMapping($rows, $otherKey, [$pitch], '60', '120', '');
$html = Views::spielplusImport('csrf', $rows, $importer->mappings($rows),
    [['id' => $pitch, 'type' => 'pitch', 'name' => 'Platz 1']], null, null, (new App\TeamService($pdo))->all());
checkTeamImport(str_contains($html, '<td data-spielplus-status>Mannschaftszuordnung fehlt</td>'),
    'The preview must identify a missing team even when a pitch is assigned.');
try {
    $importer->import($rows, [$key => [$pitch], $otherKey => [$pitch]], $actor, ['0', '1']);
    throw new RuntimeException('An unassigned team was accepted.');
} catch (RuntimeException $exception) {
    checkTeamImport(str_contains($exception->getMessage(), 'aktive Vereinsmannschaft'), 'Every selected game requires a team.');
}
checkTeamImport((int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() === 0,
    'A missing team must not partially import other games.');
$importer->import($rows, [$key => [$pitch]], $actor, ['0']);
$importer->saveMapping($rows, $otherKey, [$pitch], '60', '120', $e1);
$importer->import($importer->classify($rows), [$otherKey => [$pitch]], $actor, ['1']);
$stored = $pdo->query("SELECT o.id, o.title, o.team_name, o.opponent FROM booking_occurrences o
    JOIN spielplus_import_keys k ON k.occurrence_id = o.id WHERE k.game_key IN (SHA2('1', 256), SHA2('2', 256)) ORDER BY o.id")->fetchAll();
checkTeamImport($stored[0]['title'] === '' && $stored[0]['team_name'] === 'E1' && $stored[0]['opponent'] === 'Gast',
    'Selected teams and opponents must be stored separately.');
$otherId = (int) $stored[1]['id'];
$pdo->prepare("UPDATE booking_occurrences SET title = 'Anderer Verein / Gegner', team_name = NULL, opponent = NULL WHERE id = ?")->execute([$otherId]);
$importer->saveMapping($importer->classify($rows), $otherKey, [$pitch], '60', '120', '');
$importer->saveMapping($importer->classify($rows), $otherKey, [$pitch], '60', '120', $e1);
$legacyChanged = $importer->classify($rows);
checkTeamImport($legacyChanged[1]['status'] === 'Geändert'
    && SpielplusImport::displayTitle($legacyChanged[1]['booking_preview']) === 'E1 / Gegner',
    'Selecting a team must propose the structured form of an unchanged legacy title.');
$importer->import($legacyChanged, [$otherKey => [$pitch]], $actor, ['1']);
$legacyStored = $pdo->query("SELECT title, team_name, opponent FROM booking_occurrences WHERE id = {$otherId}")->fetch();
checkTeamImport($legacyStored === ['title' => '', 'team_name' => 'E1', 'opponent' => 'Gegner'],
    'A known legacy fixture title must be converted without duplicating it as a note.');
$extra = SpielplusImport::parse($header
    . "Frauen\tSportzentrum\tKaufering\t05.10.2026\t18:00\t3\tWeiterer Verein\tGast\n");
$extraKey = SpielplusImport::teamKey('Weiterer Verein', 'Frauen');
$importer->saveMapping($extra, $extraKey, [$pitch], '60', '120', $e1);
$importer->import($extra, [$extraKey => [$pitch]], $actor, ['0']);
$extraId = (int) $pdo->query("SELECT occurrence_id FROM spielplus_import_keys WHERE game_key = SHA2('3', 256)")->fetchColumn();
$pdo->prepare("UPDATE booking_occurrences SET title = 'Manuell / mit Schrägstrich', team_name = NULL, opponent = NULL WHERE id = ?")->execute([$extraId]);
$importer->saveMapping($importer->classify($extra), $extraKey, [$pitch], '60', '120', '');
$importer->saveMapping($importer->classify($extra), $extraKey, [$pitch], '60', '120', $e1);
$manualLegacy = $importer->classify($extra);
$importer->import($manualLegacy, [$extraKey => [$pitch]], $actor, ['0']);
$manualStored = $pdo->query("SELECT title, team_name, opponent FROM booking_occurrences WHERE id = {$extraId}")->fetch();
checkTeamImport($manualStored === ['title' => 'Manuell / mit Schrägstrich', 'team_name' => 'E1', 'opponent' => 'Gast'],
    'A manually changed legacy title must be preserved rather than split on a slash.');
$id = (int) $stored[0]['id'];
checkTeamImport($importer->classify($rows)[0]['status'] === 'Bereits importiert', 'A new import must not immediately be marked changed.');
$pdo->prepare('UPDATE booking_occurrences SET title = ?, private_notes = ? WHERE id = ?')->execute(['Mein Hinweis', 'Intern', $id]);
$importer->saveMapping($importer->classify($rows), $key, [$pitch2], '30', '75', $e1);
$changed = $importer->classify($rows);
checkTeamImport(array_keys($changed[0]['changes']) === ['Plätze'], 'A manual note must not turn a pitch-only change into a title change.');
$importer->import($changed, [$key => [$pitch2]], $actor, ['0']);
$stored = $pdo->query("SELECT title, team_name, opponent, private_notes FROM booking_occurrences WHERE id = {$id}")->fetch();
checkTeamImport($stored === ['title' => 'Mein Hinweis', 'team_name' => 'E1', 'opponent' => 'Gast', 'private_notes' => 'Intern'],
    'Pitch-only changes must preserve the note, team and opponent.');
$changedRows = $rows;
$changedRows[0]['Gastmannschaft'] = str_repeat('Ä', 121);
$changed = $importer->classify($changedRows);
checkTeamImport($changed[0]['status'] === 'Geändert'
    && SpielplusImport::displayTitle($changed[0]['booking_preview']) === "E1 / " . str_repeat('Ä', 120) . "\nMein Hinweis",
    'The proposed update must preserve the note and show the truncated opponent.');
$importer->import($changed, [$key => [$pitch2]], $actor, ['0']);
$stored = $pdo->query("SELECT title, team_name, opponent, private_notes FROM booking_occurrences WHERE id = {$id}")->fetch();
checkTeamImport($stored['title'] === 'Mein Hinweis' && $stored['team_name'] === 'E1'
    && $stored['opponent'] === str_repeat('Ä', 120) && $stored['private_notes'] === 'Intern',
    'Source updates must preserve notes and limit the opponent to 120 characters.');
checkTeamImport($importer->classify($changedRows)[0]['status'] === 'Bereits importiert', 'Updated games must become unchanged.');
$importer->saveMapping($importer->classify($changedRows), $key, [$pitch2], '30', '75', $e2);
$changed = $importer->classify($changedRows);
checkTeamImport($changed[0]['changes']['Mannschaft'] === ['old' => 'E1', 'new' => 'E2'], 'Changing the team must appear in the preview.');
$importer->import($changed, [$key => [$pitch2]], $actor, ['0']);
checkTeamImport($pdo->query("SELECT team_name FROM booking_occurrences WHERE id = {$id}")->fetchColumn() === 'E2',
    'The selected team must update the existing game.');
$pdo->prepare('UPDATE teams SET is_active = 0 WHERE id = ?')->execute([$e2]);
$mapping = $importer->mappings($changedRows);
checkTeamImport($mapping[$key]['team_id'] === $e2 && !$mapping[$key]['team_valid'], 'Inactive mappings must remain visible.');
$html = Views::spielplusImport('csrf', $changedRows, $mapping, [], null, null, (new App\TeamService($pdo))->all());
checkTeamImport(str_contains($html, '<td class="spielplus-missing" data-spielplus-internal-label>Mannschaft nicht verfügbar</td>'),
    'Unavailable selections must be highlighted.');
try {
    $importer->import($importer->classify($changedRows), [$key => [$pitch2]], $actor, ['0']);
    throw new RuntimeException('An inactive team was accepted.');
} catch (RuntimeException $exception) {
    checkTeamImport(str_contains($exception->getMessage(), 'gültige aktive Mannschaft'), 'Inactive saved teams must block import.');
}
$pdo->prepare('DELETE FROM teams WHERE id = ?')->execute([$e2]);
checkTeamImport(!$importer->mappings($changedRows)[$key]['team_valid'], 'Deleted mappings must remain unavailable.');
$importer->saveMapping($importer->classify($changedRows), $key, [$pitch2], '30', '75', '');
$changed = $importer->classify($changedRows);
try {
    $importer->import($changed, [$key => [$pitch2]], $actor, ['0']);
    throw new RuntimeException('A note was silently overwritten.');
} catch (RuntimeException $exception) {
    checkTeamImport(str_contains($exception->getMessage(), 'aktive Vereinsmannschaft'), 'Removing a team must block the update.');
}
checkTeamImport($pdo->query("SELECT title FROM booking_occurrences WHERE id = {$id}")->fetchColumn() === 'Mein Hinweis',
    'A rejected update must preserve the existing note.');
echo "SpielPlus team import checks passed.\n";
