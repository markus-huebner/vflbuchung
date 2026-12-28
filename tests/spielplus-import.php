<?php
declare(strict_types=1);

use App\BookingService;
use App\Config;
use App\Database;
use App\Mailer;
use App\SpielplusImport;
use App\Views;

require getcwd() . '/www/vendor/autoload.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$config = Config::fromEnvironment('/dev/null', '/dev/null');
check((bool) preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME')), 'A dedicated test database is required.');
$pdo = Database::connect($config);
$pdo->exec("INSERT INTO users (username, name, role, status) VALUES ('importer', 'Import', 'manager', 'active')");
$actor = ['id' => (int) $pdo->lastInsertId(), 'role' => 'manager'];
$pdo->exec("INSERT INTO resources (category_id, name) SELECT id, 'Testplatz' FROM resource_categories WHERE code = 'pitch'");
$pitch = (string) $pdo->lastInsertId();
$pdo->exec("INSERT INTO resources (category_id, name) SELECT id, 'Zweiter Platz' FROM resource_categories WHERE code = 'pitch'");
$pitch2 = (string) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO teams (name) VALUES (?), (?), (?), (?)')
    ->execute(['E1 Kaufering', 'Neue E1', 'Legacy E1', str_repeat('A', 40)]);
$teamIds = $pdo->query('SELECT name, id FROM teams')->fetchAll(PDO::FETCH_KEY_PAIR);
$e1 = (string) $teamIds['E1 Kaufering'];
$newE1 = (string) $teamIds['Neue E1'];
$legacyE1 = (string) $teamIds['Legacy E1'];
$longTeam = (string) $teamIds[str_repeat('A', 40)];
$importer = new SpielplusImport($pdo, new BookingService($pdo, new Mailer($config), $config));

$header = "Mannschaftsart\tSpielstätte\tOrt\tSpieldatum\tUhrzeit\tSpielkennung\tHeimmannschaft\tGastmannschaft\n";
$data = "E-Junioren\tSportzentrum\tKaufering\t03.10.2026\t18:00\t1\tVfL Kaufering\tTSV Gegner\n"
    . "D-Juniorinnen\tSportzentrum\tKaufering\t04.10.2026\t00:30\t2\t(SG) VfL Kaufering/Partner\tGast\n"
    . "Herren\tSportplatz\tLandsberg\t05.10.2026\t13:00\t3\tVfL Kaufering\tGast\n"
    . "Herren\tSportzentrum\tKaufering\t05.10.2026\t13:00\t4\tAnderer Verein\tVfL Kaufering\n"
    . "Unbekannt\tSportzentrum\tKaufering\t05.10.2026\t13:00\t5\tVfL Kaufering\tGast\n"
    . "Herren\tSportzentrum\tKaufering\t31.02.2026\t13:00\t6\tVfL Kaufering\tGast\n"
    . "Herren\tSportzentrum\tKaufering\t06.10.2026\t10:00\t7\tVfL Kaufering\tGast\n";
$rows = SpielplusImport::parse("\xFF\xFE" . mb_convert_encoding($header . $data, 'UTF-16LE', 'UTF-8'));
check(count($rows) === 7, 'The preview must include every record.');
$filenameHtml = Views::spielplusImport('csrf', $rows, $importer->mappings($rows), [], null, 'spielplan <test>.csv');
check(str_contains($filenameHtml, 'Ausgewählte Datei: <strong>spielplan &lt;test&gt;.csv</strong>'),
    'The preview must display and escape the uploaded filename.');
check(!str_contains(Views::spielplusImport('csrf', [], [], [], null, 'alt.csv'), 'alt.csv'),
    'A filename must not be shown without a preview.');
check(array_column($rows, 'status') === [
    'Importieren', 'Importieren', 'Nicht in Kaufering', 'Importieren',
    'Altersklasse nicht erkannt', 'Datum oder Uhrzeit ungültig', 'Importieren',
], 'Import eligibility must be explicit.');
$localMappings = $importer->mappings($rows);
$otherTeamKey = SpielplusImport::teamKey('Anderer Verein', 'Herren');
check(isset($localMappings[$otherTeamKey])
    && isset($localMappings[SpielplusImport::teamKey('VfL Kaufering', 'Herren')])
    && isset($localMappings[SpielplusImport::teamKey('(SG) VfL Kaufering/Partner', 'D-Juniorinnen')]),
    'Mappings must include local games regardless of the home team.');
check($importer->mappings([$rows[2]]) === [], 'A VfL home team playing outside Kaufering must not create a mapping.');
$postponedLocal = $rows[3];
$postponedLocal['Spielstätte'] = 'verlegt';
check(isset($importer->mappings([$postponedLocal])[$otherTeamKey]), 'Postponed local games retain their team mappings.');
$postponedAway = $postponedLocal;
$postponedAway['Ort'] = 'Landsberg';
check($importer->mappings([$postponedAway]) === [], 'Postponed games outside Kaufering must not create mappings.');
$caseInsensitive = $rows[3];
$caseInsensitive['Ort'] = ' KAUFERING ';
check(isset($importer->mappings([$caseInsensitive])[$otherTeamKey]), 'The location comparison must ignore case and surrounding whitespace.');
try {
    $importer->saveMapping([$postponedAway], $otherTeamKey, [$pitch], '60', '120', 'Anderer Verein');
    throw new RuntimeException('A mapping for a nonlocal game should fail.');
} catch (RuntimeException $exception) {
    check(str_contains($exception->getMessage(), 'nicht in der aktuellen Vorschau'),
        'Saving settings for a nonlocal game must be rejected.');
}
$html = Views::spielplusImport('csrf', $rows, $importer->mappings($rows), [
    ['id' => $pitch, 'type' => 'pitch', 'name' => 'Testplatz'],
    ['id' => $pitch2, 'type' => 'pitch', 'name' => 'Zweiter Platz'],
]);
check(str_contains($html, 'Vorschau: 7 Datensätze')
    && str_contains($html, 'Nicht in Kaufering')
    && str_contains($html, 'class="spielplus-skipped"')
    && str_contains($html, 'aria-expanded="false" aria-controls="spielplus-preview-0"')
    && str_contains($html, '<tr id="spielplus-preview-0" class="spielplus-booking-preview" hidden><td colspan="12">')
    && str_contains($html, 'class="spielplus-preview-card"')
    && str_contains($html, '<p class="event-dialog-category">Spiel</p>')
    && !str_contains($html, '<dt>Status</dt>')
    && !str_contains($html, '<dt>Kabinen</dt>')
    && !str_contains($html, '<dt>Wiederholung</dt>')
    && str_contains($html, '<td data-spielplus-status>Mannschafts- und Platzzuordnung fehlen</td>')
    && str_contains($html, '<dt>Beginn</dt><dd data-spielplus-start>03.10.2026 17:00</dd>')
    && str_contains($html, '<dt>Ende</dt><dd data-spielplus-end>03.10.2026 19:30</dd>')
    && str_contains($html, 'Altersklasse nicht erkannt'), 'The preview must display booking data and mark ignored records.');
check(str_contains($html, 'name="selected_games[]" value="0"')
    && preg_match('/name="selected_games\[\]" value="0"[^>]* checked>/', $html) === 1
    && preg_match('/name="selected_games\[\]" value="2"[^>]* disabled>/', $html) === 1,
    'Eligible games must be selected by default; ignored games must not be selectable.');
check(str_contains($html, 'data-spielplus-select-all')
    && str_contains($html, 'data-spielplus-team-select="' . SpielplusImport::teamKey('VfL Kaufering', 'E-Junioren') . '"')
    && str_contains($html, 'data-spielplus-game="' . SpielplusImport::teamKey('VfL Kaufering', 'E-Junioren') . '"'),
    'The preview must expose all-games and team selection controls.');
check(str_contains($html, 'data-spielplus-mapping="' . $otherTeamKey . '"')
    && preg_match('/name="selected_games\[\]" value="3"[^>]* checked>/', $html) === 1,
    'Local games with other home teams must be selectable and appear in the mapping table.');
$missingHome = SpielplusImport::parse($header . "Herren\tSportzentrum\tKaufering\t05.10.2026\t13:00\t\t\tGast\n");
check($missingHome[0]['status'] === 'Mannschaftsangaben fehlen' && $importer->mappings($missingHome) === [],
    'Games without a home team must not be importable or create mappings.');
$htmlSelection = Views::spielplusImport('csrf', $rows, $importer->mappings($rows), [], ['1']);
check(preg_match('/name="selected_games\[\]" value="0"[^>]* checked>/', $htmlSelection) === 0
    && preg_match('/name="selected_games\[\]" value="1"[^>]* checked>/', $htmlSelection) === 1
    && str_contains($htmlSelection, '<td data-spielplus-status></td>'),
    'The preview must preserve a selection after a failed import.');
$map = [
    SpielplusImport::teamKey('VfL Kaufering', 'E-Junioren') => [$pitch, $pitch2],
    SpielplusImport::teamKey('(SG) VfL Kaufering/Partner', 'D-Juniorinnen') => [$pitch],
    SpielplusImport::teamKey('VfL Kaufering', 'Herren') => [$pitch2],
];
$previews = $importer->saveMapping($rows, SpielplusImport::teamKey('VfL Kaufering', 'E-Junioren'), [$pitch, $pitch2], '30', '75', $e1);
check($previews[0] === ['start' => '03.10.2026 17:30', 'end' => '03.10.2026 19:15', 'title' => 'E1 Kaufering / TSV Gegner', 'truncated' => false], 'Saved settings must update the preview.');
$anotherSession = new SpielplusImport($pdo, new BookingService($pdo, new Mailer($config), $config));
$saved = $anotherSession->mappings($rows);
check($saved[SpielplusImport::teamKey('VfL Kaufering', 'E-Junioren')]['ids'] === [$pitch, $pitch2]
    && $saved[SpielplusImport::teamKey('VfL Kaufering', 'E-Junioren')]['warmup'] === 30
    && $saved[SpielplusImport::teamKey('VfL Kaufering', 'E-Junioren')]['duration'] === 75
    && $saved[SpielplusImport::teamKey('VfL Kaufering', 'E-Junioren')]['internal_name'] === 'E1 Kaufering'
    && $saved[SpielplusImport::teamKey('VfL Kaufering', 'Herren')]['ids'] === [],
    'Mappings must persist without an import and distinguish teams with the same name.');
check($saved[SpielplusImport::teamKey('VfL Kaufering', 'Herren')]['duration'] === 120, 'Older teams default to 120 minutes.');
check($saved[SpielplusImport::teamKey('VfL Kaufering', 'Herren')]['internal_name'] === 'VfL Kaufering',
    'The internal name defaults to the original SpielPlus name.');
$legacyKey = SpielplusImport::teamKey('VfL Kaufering', 'Herren');
$pdo->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)')
    ->execute([$legacyKey, '{"warmup":45,"duration":110}']);
$legacy = $anotherSession->mappings($rows)[$legacyKey];
check($legacy['internal_name'] === 'VfL Kaufering' && $legacy['warmup'] === 45 && $legacy['duration'] === 110,
    'Mappings saved before internal names were introduced must remain compatible.');
check($saved[SpielplusImport::teamKey('(SG) VfL Kaufering/Partner', 'D-Juniorinnen')]['warmup'] === 60,
    'Default warm-up must remain 60 minutes.');
$savedHtml = Views::spielplusImport('csrf', $rows, $saved, [
    ['id' => $pitch, 'type' => 'pitch', 'name' => 'Testplatz'],
    ['id' => $pitch2, 'type' => 'pitch', 'name' => 'Zweiter Platz'],
], ['0']);
check(str_contains($savedHtml, '<th>Heimmannschaft (SpielPlus)</th><th>Mannschaft</th><th>Gastmannschaft</th>')
    && str_contains($savedHtml, '<td>VfL Kaufering (E-Junioren)</td><td data-spielplus-game-team>E1 Kaufering</td><td>TSV Gegner</td>')
    && str_contains($savedHtml, 'data-spielplus-start>03.10.2026 17:30</dd>')
    && str_contains($savedHtml, 'data-spielplus-end>03.10.2026 19:15</dd>')
    && str_contains($savedHtml, 'class="spielplus-selected"')
    && str_contains($savedHtml, 'class="spielplus-unselected"')
    && str_contains($savedHtml, '<td data-spielplus-status></td>'),
    'Saved times and selection colors must be present in the initial preview.');
check((int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() === 0, 'Saving a mapping must not import games.');
try {
    $importer->import($rows, [], $actor, ['0']);
    throw new RuntimeException('An incomplete mapping should fail.');
} catch (RuntimeException $exception) {
    check(str_contains($exception->getMessage(), 'aktiven Platz'), 'Expected missing mapping error.');
}
check((int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() === 0, 'Invalid mappings must not create bookings.');
try {
    $importer->import($rows, $map, $actor, ['0', '1', '6']);
    throw new RuntimeException('An absent team should fail.');
} catch (RuntimeException $exception) {
    check(str_contains($exception->getMessage(), 'aktive Vereinsmannschaft'), 'A missing team must block the whole selection.');
}
check((int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() === 0, 'Missing teams must not partially import games.');
$importer->saveMapping($rows, SpielplusImport::teamKey('(SG) VfL Kaufering/Partner', 'D-Juniorinnen'), [$pitch], '60', '120', $e1);
$importer->saveMapping($rows, $legacyKey, [$pitch2], '45', '110', $e1);
foreach ([[], ['2'], ['99'], ['0', '0']] as $invalidSelection) {
    try {
        $importer->import($rows, $map, $actor, $invalidSelection);
        throw new RuntimeException('An invalid selection should fail.');
    } catch (RuntimeException $exception) {
        check(str_contains($exception->getMessage(), $invalidSelection === [] ? 'mindestens ein Spiel' : 'Spielauswahl'),
            'Invalid or ineligible selections must be rejected.');
    }
}
check($importer->import($rows, $map, $actor, ['0', '1', '6']) === 3, 'Selected eligible games should be imported.');
$stored = $pdo->query('SELECT o.title, o.team_name, o.opponent, o.game_start_time, o.starts_at, o.ends_at, a.resource_id
    FROM booking_occurrences o JOIN booking_resource_assignments a ON a.occurrence_id = o.id ORDER BY o.id, a.resource_id')->fetchAll();
check(SpielplusImport::displayTitle($stored[0]) === 'E1 Kaufering / TSV Gegner', 'The selected team must be used for the fixture title.');
check($stored[0]['game_start_time'] === '18:00:00' && $stored[0]['starts_at'] === '2026-10-03 15:30:00'
    && $stored[0]['ends_at'] === '2026-10-03 17:15:00', 'The saved team times must determine the reservation.');
check($stored[2]['game_start_time'] === '00:30:00' && $stored[2]['starts_at'] === '2026-10-03 21:30:00'
    && $stored[2]['ends_at'] === '2026-10-04 00:30:00', 'Older youth and midnight kickoff must use the correct dates and duration.');
check(array_map('strval', array_column($stored, 'resource_id')) === [$pitch, $pitch2, $pitch, $pitch2], 'Each team must get its own selected pitches.');
$saved = $importer->mappings($rows);
foreach ($map as $key => $ids) {
    check($saved[$key]['ids'] === $ids, 'Team mappings must persist independently.');
}
$html = Views::spielplusImport('csrf', $rows, $importer->mappings($rows), [
    ['id' => $pitch, 'type' => 'pitch', 'name' => 'Testplatz'],
    ['id' => $pitch2, 'type' => 'pitch', 'name' => 'Zweiter Platz'],
]);
check(str_contains($html, '>Testplatz, Zweiter Platz</dd>'), 'The expanded preview must show saved pitches.');
check(str_contains($html, '<th>Mannschaftsart</th><th>Mannschaft (SpielPlus)</th><th>Zugeordnete Mannschaft</th><th>Zugeordnete Plätze</th>')
    && str_contains($html, '<ul class="list-unstyled mb-0" data-spielplus-pitch-list>')
    && str_contains($html, '<li>Testplatz</li><li>Zweiter Platz</li>')
    && str_contains($html, 'data-spielplus-dialog'), 'The team table must list the pitches and include an edit dialog.');
$teamKey = SpielplusImport::teamKey('VfL Kaufering', 'E-Junioren');
foreach (["Name\nungültig", str_repeat('x', 181), '999999'] as $invalidName) {
    try {
        $importer->saveMapping($rows, $teamKey, [$pitch], '30', '75', $invalidName);
        throw new RuntimeException('An invalid internal name should fail.');
    } catch (RuntimeException $exception) {
        check(str_contains($exception->getMessage(), 'gültige aktive Mannschaft'), 'An invalid team must be rejected.');
    }
}
$importer->saveMapping($rows, $teamKey, [$pitch], '30', '75', $longTeam);
$longRows = $rows;
$longRows[0]['Gastmannschaft'] = str_repeat('G', 145);
$longHtml = Views::spielplusImport('csrf', $longRows, $importer->mappings($longRows), [
    ['id' => $pitch, 'type' => 'pitch', 'name' => 'Testplatz'],
]);
check(str_contains($longHtml, 'data-spielplus-truncated>Der Mannschaftsname oder Gegner wurde gekürzt.')
    && preg_match('/name="selected_games\[\]" value="0"[^>]* checked>/', $longHtml) === 1,
    'Long names must be selectable and preview must indicate truncation.');
$longPreview = $importer->saveMapping($longRows, $teamKey, [$pitch], '30', '75', $longTeam);
check($longPreview[0]['truncated'] && mb_strlen($longPreview[0]['title']) === 163
    && $longPreview[0]['title'] === str_repeat('A', 40) . ' / ' . str_repeat('G', 120),
    'The preview must retain both teams and limit the opponent to 120 characters.');
$importer->saveMapping($longRows, $teamKey, [$pitch], '30', '75', $e1);
$importer->saveMapping($rows, SpielplusImport::teamKey('VfL Kaufering', 'E-Junioren'), [], '30', '75', $e1);
check($anotherSession->mappings($rows)[SpielplusImport::teamKey('VfL Kaufering', 'E-Junioren')]['ids'] === [],
    'Removing all pitches must persist without restoring old assignments.');
try {
    $importer->saveMapping($rows, SpielplusImport::teamKey('VfL Kaufering', 'E-Junioren'), [$pitch], '-1', '0', $e1);
    throw new RuntimeException('Invalid times should fail.');
} catch (RuntimeException $exception) {
    check(str_contains($exception->getMessage(), 'Warm-up-Dauer'), 'Invalid durations must be rejected.');
}

$badRows = $rows;
$badRows[1]['Uhrzeit'] = 'nicht gültig';
try {
    $importer->import($badRows, $map, $actor, ['0', '1']);
    throw new RuntimeException('An invalid booking should fail.');
} catch (RuntimeException $exception) {
    check(str_contains($exception->getMessage(), 'Spielauswahl') || str_contains($exception->getMessage(), 'Spielvorschau'),
        'Invalid and previously imported bookings must be rejected: ' . $exception->getMessage());
}
check((int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() === 3, 'A failed batch must roll back earlier bookings.');
$longParsed = SpielplusImport::parse($header . "E-Junioren\tSportzentrum\tKaufering\t07.10.2026\t18:00\t8\tVfL Kaufering\t" . str_repeat('Ä', 200) . "\n");
check($longParsed[0]['status'] === 'Importieren', 'A long opponent must not prevent import.');
$longImportPreview = SpielplusImport::bookingData($longParsed[0], $importer->mappings($longParsed)[$teamKey]);
check(mb_strlen($longImportPreview['opponent']) === 120, 'Multibyte opponents must use the character limit.');
foreach ([179, 180, 181] as $length) {
    $boundary = $rows[0];
    $boundary['Gastmannschaft'] = str_repeat('Ä', $length - mb_strlen('E1 Kaufering / '));
    $title = SpielplusImport::bookingData($boundary, ['internal_name' => 'E1 Kaufering'])['title'];
    check(mb_strlen($title) === min($length, 180), 'Titles must respect the exact 180 character boundary.');
}
$boundary['Gastmannschaft'] = str_repeat('A', 165) . ' ' . str_repeat('B', 10);
$title = SpielplusImport::bookingData($boundary, ['internal_name' => 'E1 Kaufering'])['title'];
check($title === trim($title), 'A truncated title must match booking normalization.');
$importer->import($longParsed, [$teamKey => [$pitch]], $actor, ['0']);
$lastTitle = $pdo->query('SELECT title FROM booking_occurrences ORDER BY id DESC LIMIT 1')->fetchColumn();
check($lastTitle === $longImportPreview['title'], 'The imported title must exactly match the preview.');
check((int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() === 4, 'Long names must import successfully.');
$newRows = $rows;
$newRows[6]['Spielkennung'] = '9';
check($importer->import($newRows, [SpielplusImport::teamKey('VfL Kaufering', 'Herren') => [$pitch2]], $actor, ['6']) === 1,
    'Unselected teams must not require a pitch mapping.');
check((int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() === 5,
    'Only the selected game must be created.');
$admin = ['id' => $actor['id'], 'role' => 'admin'];
$manual = new BookingService($pdo, new Mailer($config), $config);
$manual->create(['event_type' => 'match', 'resource_mode' => 'pitch', 'resource_ids' => [$pitch],
    'title' => 'Manuelles Spiel', 'opponent' => 'Gegner', 'game_start_time' => '18:00',
    'starts_at' => '2026-10-03T17:00', 'ends_at' => '2026-10-03T20:00'], $actor);
try {
    $manual->deleteInPeriod('2026-10-03', '2026-10-03', 'spielplus', ['id' => $actor['id'], 'role' => 'trainer']);
    throw new RuntimeException('Trainer deletion should fail.');
} catch (RuntimeException $exception) {
    check(str_contains($exception->getMessage(), 'Rechte'), 'Trainers may not delete a period.');
}
$deleted = $manual->deleteInPeriod('2026-10-03', '2026-10-03', 'spielplus', $admin);
check($deleted['deleted'] === 2, 'The filter must delete only imported games starting in the selected local period, including midnight warm-ups.');
check((int) $pdo->query("SELECT COUNT(*) FROM booking_occurrences WHERE title = 'Manuelles Spiel'")->fetchColumn() === 1,
    'Period deletion must preserve manually created matches.');
check((int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences WHERE is_spielplus_import = 1')->fetchColumn() === 3,
    'Imported games outside the range must remain.');
$duplicateData = "E-Junioren\tVERLEGT\tKaufering\t08.10.2026\t18:00\t10\tVfL Kaufering\tGast\n"
    . "E-Junioren\tSportzentrum (VerLegT)\tKaufering\t08.10.2026\t18:00\t11\tVfL Kaufering\tGast\n"
    . "E-Junioren\tSportzentrum\tKaufering\t08.10.2026\t18:00\t10\tVfL Kaufering\tGast\n"
    . "E-Junioren\tSportzentrum\tKaufering\t09.10.2026\t18:00\t10\tVfL Kaufering\tGast\n"
    . "E-Junioren\tSportzentrum\tKaufering\t07.10.2026\t18:00\t8\tVfL Kaufering\t" . str_repeat('Ä', 200) . "\n"
    . "E-Junioren\tSportzentrum\tKaufering\t11.10.2026\t18:00\t\tVfL Kaufering\tGast\n"
    . "E-Junioren\tSportzentrum\tKaufering\t12.10.2026\t18:00\t\tVfL Kaufering\tGast\n";
$duplicates = $importer->classify(SpielplusImport::parse($header . $duplicateData));
check(array_column($duplicates, 'status') === ['Spiel verlegt', 'Spiel verlegt', 'Importieren',
    'Duplikat in der Datei', 'Bereits importiert', 'Importieren', 'Importieren'],
    'Postponed games and duplicate identifiers must be classified without blocking missing identifiers.');
$duplicateHtml = Views::spielplusImport('csrf', $duplicates, $importer->mappings($duplicates), [
    ['id' => $pitch, 'type' => 'pitch', 'name' => 'Testplatz'],
]);
check(str_contains($duplicateHtml, 'data-spielplus-filter="imported">')
    && str_contains($duplicateHtml, 'data-spielplus-filter="postponed">')
    && str_contains($duplicateHtml, 'data-spielplus-filter="away">')
    && str_contains($duplicateHtml, 'class="table table-sm spielplus-hide-imported spielplus-hide-postponed spielplus-hide-away" data-spielplus-table')
    && str_contains($duplicateHtml, '<tr class="spielplus-skipped" data-spielplus-category="imported">')
    && str_contains($duplicateHtml, 'id="spielplus-preview-4" class="spielplus-booking-preview" data-spielplus-category="imported" hidden')
    && str_contains($duplicateHtml, '<tr class="spielplus-skipped" data-spielplus-category="postponed">')
    && str_contains($duplicateHtml, 'id="spielplus-preview-0" class="spielplus-booking-preview" data-spielplus-category="postponed" hidden')
    && str_contains($html, '<tr class="spielplus-skipped" data-spielplus-category="away">')
    && str_contains($html, 'id="spielplus-preview-2" class="spielplus-booking-preview" data-spielplus-category="away" hidden'),
    'Filters must have the requested defaults and target each game and its preview.');
foreach ([0, 1, 3, 4] as $index) {
    check(preg_match('/name="selected_games\[\]" value="' . $index . '"[^>]* disabled>/', $duplicateHtml) === 1,
        'Postponed and duplicate games must not be selectable.');
}
check($importer->import($duplicates, [$teamKey => [$pitch]], $actor, ['2', '5', '6']) === 3,
    'The first valid identifier and games without identifiers must import.');
$rechecked = $importer->classify($duplicates);
check($rechecked[2]['status'] === 'Bereits importiert' && $rechecked[3]['status'] === 'Duplikat in der Datei'
    && $rechecked[5]['status'] === 'Importieren', 'Repeated imports must identify saved keys but allow empty keys.');
check(isset($importer->mappings([$rechecked[2]])[$teamKey]),
    'Team settings must be available even when all games are already imported.');
check(isset($importer->mappings([$rechecked[0]])[$teamKey]),
    'Team settings must be available for postponed games.');
$unknownTeam = $rechecked[0];
$unknownTeam['Heimmannschaft'] = 'VfL Kaufering Weitere Mannschaft';
$unknownTeam['Mannschaftsart'] = 'Unbekannt';
$unknownKey = SpielplusImport::teamKey($unknownTeam['Heimmannschaft'], $unknownTeam['Mannschaftsart']);
check(array_key_exists($unknownKey, $importer->mappings([$unknownTeam]))
    && $importer->mappings([$unknownTeam])[$unknownKey]['duration'] === null,
    'Teams with an unknown age category must be editable without inventing a duration.');
$unknownHtml = Views::spielplusImport('csrf', [$unknownTeam], $importer->mappings([$unknownTeam]), []);
check(str_contains($unknownHtml, '<td class="spielplus-missing" data-spielplus-internal-label>Keine Zuordnung</td>')
    && str_contains($unknownHtml, '<td class="spielplus-missing" data-spielplus-pitch-cell><ul class="list-unstyled mb-0" data-spielplus-pitch-list><li>Keine Zuordnung</li>')
    && str_contains($unknownHtml, '<td class="spielplus-missing" data-spielplus-duration-cell><span data-spielplus-duration-label>–</span>'),
    'Missing teams, pitches and duration must have highlighted cells without list bullets.');
try {
    $importer->import($duplicates, [$teamKey => [$pitch]], $actor, ['2']);
    throw new RuntimeException('A duplicate import should fail.');
} catch (RuntimeException $exception) {
    check(str_contains($exception->getMessage(), 'bereits importierte'), 'Stale previews must not import duplicates.');
}
$changedRows = [$duplicates[2]];
$changedRows[0]['Spieldatum'] = '09.10.2026';
$changedRows[0]['Uhrzeit'] = '19:30';
$changedRows[0]['Gastmannschaft'] = 'Neuer Gegner';
$changed = $importer->classify($changedRows);
check($changed[0]['status'] === 'Geändert'
    && $changed[0]['changes']['Spieldatum'] === ['old' => '08.10.2026', 'new' => '09.10.2026']
    && $changed[0]['changes']['Gastmannschaft'] === ['old' => 'Gast', 'new' => 'Neuer Gegner']
    && !isset($changed[0]['changes']['Ort']), 'Only changed source fields must be reported.');
$changedHtml = Views::spielplusImport('csrf', $changed, $importer->mappings($changed), [
    ['id' => $pitch, 'type' => 'pitch', 'name' => 'Testplatz'],
]);
check(str_contains($changedHtml, 'class="spielplus-changed"')
    && str_contains($changedHtml, 'class="spielplus-preview-card spielplus-preview-card-changed"')
    && !str_contains($changedHtml, 'data-spielplus-category=')
    && str_contains($changedHtml, 'Alt: 08.10.2026<br>Neu: 09.10.2026')
    && preg_match('/name="selected_games\[\]" value="0"[^>]* checked>/', $changedHtml) === 1,
    'Changed games must be selectable, yellow and show old and new values.');
$occurrenceId = (int) $pdo->query("SELECT occurrence_id FROM spielplus_import_keys WHERE game_key = '" . hash('sha256', '10') . "'")->fetchColumn();
$pdo->prepare('UPDATE booking_occurrences SET private_notes = ? WHERE id = ?')->execute(['Notiz behalten', $occurrenceId]);
$countBefore = (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn();
check($importer->import($changed, [$teamKey => [$pitch2]], $actor, ['0']) === 1,
    'Changed games must update the existing booking.');
$updated = $pdo->query("SELECT title, team_name, opponent, starts_at, game_start_time, private_notes FROM booking_occurrences WHERE id = {$occurrenceId}")->fetch();
check(SpielplusImport::displayTitle($updated) === 'E1 Kaufering / Neuer Gegner'
    && $updated['starts_at'] === '2026-10-09 17:00:00'
    && $updated['game_start_time'] === '19:30:00' && $updated['private_notes'] === 'Notiz behalten'
    && (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() === $countBefore,
    'The existing booking must use updated times, title and preserved notes without creating a duplicate.');
check((string) $pdo->query("SELECT resource_id FROM booking_resource_assignments WHERE occurrence_id = {$occurrenceId}")->fetchColumn() === $pitch2,
    'The updated booking must use the current pitch mapping.');
check($importer->classify($changedRows)[0]['status'] === 'Bereits importiert',
    'After an update the current source data must become the new baseline.');
$importer->saveMapping($importer->classify($changedRows), $teamKey, [], '30', '75', $e1);
$emptyMapping = $importer->classify($changedRows);
check($emptyMapping[0]['status'] === 'Geändert' && $emptyMapping[0]['changes']['Plätze']['new'] === 'Keine',
    'Removing every mapped pitch must display the proposed change but require a new assignment.');
$importer->saveMapping($emptyMapping, $teamKey, [$pitch2], '30', '75', $e1);
check($importer->classify($changedRows)[0]['status'] === 'Bereits importiert', 'Reverting a mapping must remove its pitch change.');
$importer->saveMapping($importer->classify($changedRows), $teamKey, [$pitch], '30', '75', $e1);
$pitchChanged = $importer->classify($changedRows);
check($pitchChanged[0]['status'] === 'Geändert'
    && $pitchChanged[0]['changes']['Plätze'] === ['old' => 'Zweiter Platz', 'new' => 'Testplatz'],
    'Changed team assignments must be shown as old and new pitches for imported games.');
$pitchHtml = Views::spielplusImport('csrf', $pitchChanged, $importer->mappings($pitchChanged), [
    ['id' => $pitch, 'type' => 'pitch', 'name' => 'Testplatz'],
]);
check(str_contains($pitchHtml, 'Alt: Zweiter Platz<br>Neu: Testplatz'), 'The preview must display the changed pitch.');
check((string) $pdo->query("SELECT resource_id FROM booking_resource_assignments WHERE occurrence_id = {$occurrenceId}")->fetchColumn() === $pitch2,
    'Saving a team mapping must not immediately change the existing booking.');
$importer->import($pitchChanged, [$teamKey => [$pitch]], $actor, ['0']);
$pitchUpdated = $pdo->query("SELECT title, starts_at, ends_at, game_start_time, private_notes FROM booking_occurrences WHERE id = {$occurrenceId}")->fetch();
check($pitchUpdated['title'] === $updated['title'] && $pitchUpdated['starts_at'] === $updated['starts_at']
    && $pitchUpdated['game_start_time'] === $updated['game_start_time'] && $pitchUpdated['private_notes'] === 'Notiz behalten'
    && (string) $pdo->query("SELECT resource_id FROM booking_resource_assignments WHERE occurrence_id = {$occurrenceId}")->fetchColumn() === $pitch,
    'A pitch-only update must change the assignment and preserve the other booking data.');
check($importer->classify($changedRows)[0]['status'] === 'Bereits importiert', 'Updated pitch assignments must no longer be marked changed.');
$settingsCases = [
    ['name' => $newE1, 'warmup' => '30', 'duration' => '75', 'field' => 'Mannschaft',
        'old' => 'E1 Kaufering', 'new' => 'Neue E1'],
    ['name' => $newE1, 'warmup' => '45', 'duration' => '75', 'field' => 'Belegungsbeginn',
        'old' => '09.10.2026 19:00', 'new' => '09.10.2026 18:45'],
    ['name' => $newE1, 'warmup' => '45', 'duration' => '90', 'field' => 'Belegungsende',
        'old' => '09.10.2026 20:45', 'new' => '09.10.2026 21:00'],
];
foreach ($settingsCases as $case) {
    $importer->saveMapping($importer->classify($changedRows), $teamKey, [$pitch], $case['warmup'], $case['duration'], $case['name']);
    $settingsChanged = $importer->classify($changedRows);
    check($settingsChanged[0]['status'] === 'Geändert'
        && $settingsChanged[0]['changes'][$case['field']] === ['old' => $case['old'], 'new' => $case['new']],
        'A changed import setting must expose its old and proposed booking value.');
    $settingsHtml = Views::spielplusImport('csrf', $settingsChanged, $importer->mappings($settingsChanged), [
        ['id' => $pitch, 'type' => 'pitch', 'name' => 'Testplatz'],
    ]);
    check(str_contains($settingsHtml, 'Alt: ' . $case['old'] . '<br>Neu: ' . $case['new']),
        'The changed import setting must appear in the preview.');
    check($importer->import($settingsChanged, [$teamKey => [$pitch]], $actor, ['0']) === 1,
        'A settings-only change must update the existing game.');
    check($importer->classify($changedRows)[0]['status'] === 'Bereits importiert'
        && (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() === $countBefore,
        'An updated game must no longer be changed or duplicated.');
}
$settingsUpdated = $pdo->query("SELECT title, team_name, opponent, starts_at, ends_at, private_notes FROM booking_occurrences WHERE id = {$occurrenceId}")->fetch();
check(SpielplusImport::displayTitle($settingsUpdated) === 'Neue E1 / Neuer Gegner'
    && $settingsUpdated['starts_at'] === '2026-10-09 16:45:00'
    && $settingsUpdated['ends_at'] === '2026-10-09 19:00:00'
    && $settingsUpdated['private_notes'] === 'Notiz behalten',
    'Settings-only updates must apply the new title and UTC times while preserving notes.');
$importer->saveMapping($importer->classify($changedRows), $teamKey, [$pitch2], '30', '75', $e1);
$staleSettings = $importer->classify($changedRows);
$importer->saveMapping($staleSettings, $teamKey, [$pitch2], '35', '75', $e1);
try {
    $importer->import($staleSettings, [$teamKey => [$pitch2]], $actor, ['0']);
    throw new RuntimeException('An outdated settings preview should fail.');
} catch (RuntimeException $exception) {
    check(str_contains(mb_strtolower($exception->getMessage()), 'vorschau'), 'Changed settings must invalidate an old preview.');
}
$importer->saveMapping($importer->classify($changedRows), $teamKey, [$pitch2], '30', '75', $e1);
$combined = $importer->classify($changedRows);
check(isset($combined[0]['changes']['Plätze'], $combined[0]['changes']['Mannschaft'],
    $combined[0]['changes']['Belegungsbeginn'], $combined[0]['changes']['Belegungsende']),
    'Combined mapping changes must all be shown together.');
$importer->import($combined, [$teamKey => [$pitch2]], $actor, ['0']);
check($importer->classify($changedRows)[0]['status'] === 'Bereits importiert',
    'Combined mapping changes must update the existing booking.');
$importer->saveMapping($importer->classify($changedRows), $teamKey, [$pitch2], '30', '75', $e1);
$postponed = $changedRows;
$postponed[0]['Spielstätte'] = 'VERLEGT';
check($importer->classify($postponed)[0]['status'] === 'Spiel verlegt',
    'Postponed games remain excluded even when previously imported.');
$legacyRow = [$duplicates[4]];
$pdo->prepare('UPDATE spielplus_import_keys SET source_data = NULL WHERE game_key = ?')
    ->execute([hash('sha256', '8')]);
$legacyRow[0]['Uhrzeit'] = '20:00';
$legacyChanged = $importer->classify($legacyRow);
check($legacyChanged[0]['status'] === 'Geändert'
    && isset($legacyChanged[0]['changes']['Plätze'], $legacyChanged[0]['changes']['Belegungsbeginn'],
        $legacyChanged[0]['changes']['Belegungsende'], $legacyChanged[0]['changes']['Anstoß (Buchung)'])
    && !isset($legacyChanged[0]['changes']['Uhrzeit']),
    'Legacy imports must compare the existing booking without inventing source changes.');
$importer->import($legacyChanged, [$teamKey => [$pitch2]], $actor, ['0']);
check($importer->classify($legacyRow)[0]['status'] === 'Bereits importiert'
    && $pdo->query("SELECT source_data FROM spielplus_import_keys WHERE game_key = SHA2('8', 256)")->fetchColumn() === null,
    'Updating a legacy booking must not establish an unverified source baseline or create duplicates.');
$legacyId = (int) $pdo->query("SELECT occurrence_id FROM spielplus_import_keys WHERE game_key = SHA2('8', 256)")->fetchColumn();
check($pdo->query("SELECT game_start_time FROM booking_occurrences WHERE id = {$legacyId}")->fetchColumn() === '20:00:00',
    'The proposed kickoff must be applied to legacy bookings.');
$importer->saveMapping($importer->classify($legacyRow), $teamKey, [$pitch2], '40', '80', $legacyE1);
$legacySettings = $importer->classify($legacyRow);
check(isset($legacySettings[0]['changes']['Mannschaft'], $legacySettings[0]['changes']['Belegungsbeginn'],
    $legacySettings[0]['changes']['Belegungsende']), 'Legacy games must detect name and timing settings changes.');
$importer->import($legacySettings, [$teamKey => [$pitch2]], $actor, ['0']);
check($importer->classify($legacyRow)[0]['status'] === 'Bereits importiert'
    && $pdo->query("SELECT source_data FROM spielplus_import_keys WHERE game_key = SHA2('8', 256)")->fetchColumn() === null,
    'Updating legacy settings must not fabricate a source baseline.');
$importer->saveMapping($importer->classify($changedRows), $teamKey, [$pitch2], '30', '75', $e1);
$stale = $importer->classify($changedRows);
$later = $changedRows;
$later[0]['Uhrzeit'] = '20:00';
$later = $importer->classify($later);
$importer->import($later, [$teamKey => [$pitch2]], $actor, ['0']);
try {
    $importer->import($stale, [$teamKey => [$pitch2]], $actor, ['0']);
    throw new RuntimeException('An outdated preview should fail.');
} catch (RuntimeException $exception) {
    check(str_contains(mb_strtolower($exception->getMessage()), 'vorschau'), 'An outdated preview must not overwrite newer changes.');
}
$manual->deleteInPeriod('2026-10-09', '2026-10-09', 'spielplus', $admin);
check($importer->classify($duplicates)[2]['status'] === 'Importieren', 'Deleting an import must release its identifier.');
$localOther = $importer->classify([$rows[3]]);
$importer->saveMapping($localOther, $otherTeamKey, [$pitch], '60', '120', $e1);
$localOther = $importer->classify([$rows[3]]);
check($importer->import($localOther, [$otherTeamKey => [$pitch]], $actor, ['0']) === 1,
    'A local game must be importable even when the VfL is the away team.');
check($importer->classify([$rows[3]])[0]['status'] === 'Bereits importiert',
    'The local game with another home team must be recorded as imported.');
$notificationSuffix = bin2hex(random_bytes(5));
$notificationEmail = "spielplus-{$notificationSuffix}@example.test";
$pdo->prepare(
    "INSERT INTO users (email, username, name, role, status)
     VALUES (?, ?, 'SpielPlus Trainer', 'trainer', 'active')"
)->execute([$notificationEmail, "spielplus-{$notificationSuffix}"]);
$notificationTrainerId = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO user_teams (user_id, team_id) VALUES (?, ?)')->execute([$notificationTrainerId, $e1]);
$endpoint = "https://example.test/spielplus-{$notificationSuffix}";
$pdo->prepare(
    'INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, public_key, auth_token, content_encoding)
     VALUES (?, ?, ?, ?, ?, ?)'
)->execute([$notificationTrainerId, $endpoint, hash('sha256', $endpoint, true), 'key', 'auth', 'aes128gcm']);
$futureDate = (new DateTimeImmutable('+30 days'))->format('d.m.Y');
$notificationRows = SpielplusImport::parse(
    $header . "E-Junioren\tSportzentrum\tKaufering\t{$futureDate}\t18:00\tspielplus-notification-test\tVfL Kaufering\tTSV Gegner\n"
);
$notificationTeamKey = SpielplusImport::teamKey('VfL Kaufering', 'E-Junioren');
$importer->saveMapping($notificationRows, $notificationTeamKey, [$pitch], '30', '75', $e1);
$notificationRows = $importer->classify($notificationRows);
$importer->import($notificationRows, [$notificationTeamKey => [$pitch]], $actor, ['0']);
$queuedEmails = $pdo->prepare(
    "SELECT COUNT(*) FROM booking_notifications WHERE recipient_id = ? AND heading = 'Neuer Termin angelegt'"
);
$queuedEmails->execute([$notificationTrainerId]);
$queuedPushes = $pdo->prepare(
    'SELECT COUNT(*) FROM push_deliveries d
     JOIN push_subscriptions s ON s.id = d.subscription_id WHERE s.user_id = ?'
);
$queuedPushes->execute([$notificationTrainerId]);
check((int) $queuedEmails->fetchColumn() === 1 && (int) $queuedPushes->fetchColumn() === 0,
    'Importing a game must queue its email notification without creating a push notification.');
echo "SpielPlus import checks passed.\n";
