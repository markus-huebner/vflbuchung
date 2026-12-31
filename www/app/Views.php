<?php
declare(strict_types=1);

namespace App;

final class Views
{
    public static function layout(
        string $title,
        string $content,
        ?array $user,
        string $csrfToken,
        string $appUrl,
        ?array $flash = null,
        array $clientData = []
    ): string {
        $assetRoot = dirname(__DIR__) . '/assets/build';
        $assetVersion = is_file($assetRoot . '/app.js') ? (string) filemtime($assetRoot . '/app.js') : 'dev';
        $nav = '<a class="navbar-brand fw-semibold" href="/?calendar=pitch"><img class="navbar-brand-logo" src="/assets/images/vfl-kaufering-wappen.png" alt="Wappen des VfL Kaufering"><span class="navbar-brand-title">Platz- und Busbelegung</span></a><div class="navbar-nav ms-auto flex-row align-items-center gap-3">';
        if ($user !== null) {
            $name = (string) $user['name'];
            $nav .= '<div class="user-account"><span class="user-account-name">' . Security::escape($name) . '</span>'
                . '<details class="user-actions-menu user-account-menu" id="user-menu">'
                . '<summary class="btn btn-sm user-account-trigger" aria-label="Benutzermenü">'
                . '<svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg>'
                . '</summary><div class="user-actions-menu-items">'
                . '<button type="button" data-own-profile>Mein Profil</button>'
                . (empty($user['is_beta_user']) ? '' : '<button type="button" data-own-push>Push-Benachrichtigungen <span class="badge text-bg-secondary">Beta</span></button>')
                . '<button type="button" data-own-password>Passwort ändern</button>'
                . '<form method="post" action="/?action=logout" class="m-0"><input type="hidden" name="_csrf" value="' . Security::escape($csrfToken) . '"><button type="submit">Abmelden</button></form>'
                . '</div></details>';
            if (in_array($user['role'], ['admin', 'manager'], true)) {
                $nav .= '<details class="user-actions-menu user-account-menu" id="settings-menu">'
                    . '<summary class="btn btn-sm user-account-trigger" aria-label="Einstellungen" title="Einstellungen">'
                    . '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M10 2h4l.5 2.4a8 8 0 0 1 1.8.8l2.1-1.3 2.8 2.8-1.3 2.1a8 8 0 0 1 .8 1.8L23 10v4l-2.4.5a8 8 0 0 1-.8 1.8l1.3 2.1-2.8 2.8-2.1-1.3a8 8 0 0 1-1.8.8L14 23h-4l-.5-2.4a8 8 0 0 1-1.8-.8l-2.1 1.3-2.8-2.8 1.3-2.1a8 8 0 0 1-.8-1.8L1 14v-4l2.4-.5a8 8 0 0 1 .8-1.8L2.9 5.6l2.8-2.8 2.1 1.3a8 8 0 0 1 1.8-.8z"/><circle cx="12" cy="12.5" r="3"/></svg>'
                    . '</summary><div class="user-actions-menu-items">'
                    . '<section aria-labelledby="settings-users"><h2 id="settings-users">Benutzer</h2>'
                    . ($user['role'] === 'admin' ? '<a href="/?page=users">Benutzerverwaltung</a>' : '')
                    . '<a href="/?page=registrations">Registrierungen</a></section>'
                    . '<section aria-labelledby="settings-resources"><h2 id="settings-resources">Ressourcen</h2>'
                    . ($user['role'] === 'admin' ? '<a href="/?page=resources&amp;category=pitch">Plätze</a>'
                    . '<a href="/?page=resources&amp;category=bus">Fahrzeuge</a>'
                    . '<a href="/?page=resources&amp;category=cabin">Kabinen</a>'
                    : '')
                    . '<a href="/?page=teams">Mannschaften</a>'
                    . ($user['role'] === 'admin' ? '<a href="/?page=booking-types">Buchungsarten</a>' : '')
                    . '</section>'
                    . '<section aria-labelledby="settings-bookings"><h2 id="settings-bookings">Termine</h2>'
                    . '<a href="/?page=spielplus">SpielPlus-Import</a>'
                    . '<a href="/?page=booking-mails">Mailversand</a>'
                    . '<button type="button" data-delete-period-open>Termine löschen</button>'
                    . '</section>'
                    . ($user['role'] === 'admin'
                        ? '<section aria-label="Einstellungen"><a href="/?page=functional-settings&amp;group=booking">'
                            . 'Einstellungen</a></section>' : '')
                    . '</div></details>';
            }
            $nav .= '</div>';
        } else {
            $nav .= '<a class="nav-link" href="/?page=login">Anmelden</a>';
        }
        $nav .= '</div>';

        $flashHtml = '';
        if ($flash !== null && ($flash['message'] ?? '') !== '' && ($flash['mail_success'] ?? false)) {
            $flashHtml = '<div class="alert alert-success" role="status" data-mail-feedback-success>'
                . Security::escape($flash['message']) . '</div>';
        } elseif ($flash !== null && ($flash['message'] ?? '') !== ''
            && (($flash['type'] ?? 'info') !== 'success' || ($flash['show_inline'] ?? false))) {
            $flashHtml = '<div class="alert alert-' . Security::escape($flash['type'] ?? 'info') . '" role="status">'
                . Security::escape($flash['message']) . '</div>';
        }
        $pageShellClass = str_contains($content, 'data-calendar-dashboard-layout')
            ? 'page-shell page-shell-wide'
            : 'page-shell';

        $appData = json_encode(array_merge([
            'csrfToken' => $csrfToken,
            'isLoggedIn' => $user !== null,
            'role' => $user['role'] ?? null,
            'appUrl' => $appUrl,
        ], $clientData), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);

        return '<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="csrf-token" content="' . Security::escape($csrfToken) . '">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="apple-touch-icon" href="/assets/images/push-192.png">
    <title>' . Security::escape($title) . ' · VfL Kaufering</title>
    <link rel="stylesheet" href="/assets/build/app.css?v=' . Security::escape($assetVersion) . '">
    <script>window.VereinApp=' . $appData . ';</script>
    <script src="/assets/build/app.js?v=' . Security::escape($assetVersion) . '" defer></script>
</head>
<body>
<nav class="navbar navbar-expand navbar-club"><div class="container-fluid">' . $nav . '</div></nav>
<main class="' . $pageShellClass . '">' . $flashHtml . $content . '</main>
' . self::actionConfirmationDialog() . '
' . self::mailFeedbackDialog() . '
' . ($user !== null ? self::profile($user, $csrfToken) : '') . '
' . (!empty($user['is_beta_user']) ? self::pushSettings($user, $csrfToken) : '') . '
' . ($user !== null ? self::passwordDialog($csrfToken, true) : '') . '
' . (in_array(($user['role'] ?? ''), ['admin', 'manager'], true)
    ? self::deletePeriodDialog($csrfToken)
    : '') . '
</body>
</html>';
    }

    public static function spielplusImport(
        string $csrf, array $rows, array $mapping, array $resources, ?array $selection = null, ?string $filename = null,
        array $teams = []
    ): string
    {
        $escape = static fn(string $value): string => Security::escape($value);
        $html = '<section class="panel-card p-4"><h1 class="h3">SpielPlus-Import</h1>'
            . '<p>SpielPlus-CSV auswählen und vor dem Import alle Spiele sowie die Mannschafts- und Platzzuordnung prüfen.</p>'
            . '<form method="post" action="/?action=spielplus-preview" enctype="multipart/form-data">'
            . '<input type="hidden" name="_csrf" value="' . $escape($csrf) . '">'
            . '<label class="form-label" for="spielplan">SpielPlus-Datei (maximal 2 MB)</label>'
            . '<input class="form-control mb-3" id="spielplan" name="spielplan" type="file" accept=".csv,.txt,text/csv,text/plain" required>'
            . '<button class="btn btn-primary" type="submit">Vorschau anzeigen</button></form></section>';
        if ($rows === []) {
            return $html;
        }
        $html .= '<section class="panel-card p-4 mt-3"><h2 class="h4">Vorschau: ' . count($rows) . ' Datensätze</h2>'
            . ($filename !== null && $filename !== '' ? '<p>Ausgewählte Datei: <strong>' . $escape($filename) . '</strong></p>' : '')
            . '<p>Nur Spiele in Kaufering mit gültigen Angaben werden importiert. '
            . 'Verlegte und unveränderte bereits importierte Spiele werden ausgeschlossen. Geänderte Spiele können aktualisiert werden. '
            . 'Bei früheren Importen ohne gespeicherte Spieldaten ist kein Vergleich der SpielPlus-Daten möglich; Spiele ohne Kennung können nicht auf Duplikate geprüft werden. '
            . 'Warm-up und Spieldauer können je Mannschaft angepasst werden. Überschneidungen werden nicht verhindert.</p>'
            . '<form method="post" action="/?action=spielplus-import">'
            . '<input type="hidden" name="_csrf" value="' . $escape($csrf) . '">';
        $pitchNames = [];
        foreach ($resources as $resource) {
            if ($resource['type'] === 'pitch') {
                $pitchNames[(string) $resource['id']] = (string) $resource['name'];
            }
        }
        if ($mapping !== []) {
            $html .= '<h3 class="h5">Platzzuordnung nach Mannschaft</h3>'
                . '<p>Ordne für jedes ausgewählte Spiel eine aktive Mannschaft und mindestens einen Platz zu. Änderungen werden sofort und sitzungsübergreifend gespeichert.</p>'
                . '<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Mannschaftsart</th>'
                . '<th>Mannschaft (SpielPlus)</th><th>Zugeordnete Mannschaft</th><th>Zugeordnete Plätze</th><th>Warm-up</th><th>Spieldauer</th><th>Spiele auswählen</th><th>Aktion</th></tr></thead><tbody>';
            foreach ($mapping as $key => $team) {
                $selected = $team['ids'];
                $names = [];
                foreach ($selected as $id) {
                    if (isset($pitchNames[$id])) {
                        $names[] = $pitchNames[$id];
                    }
                }
                $html .= '<tr data-spielplus-mapping="' . $escape($key) . '"><td>' . $escape($team['age'])
                    . '</td><td>' . $escape($team['team']) . '</td><td'
                    . ($team['team_id'] === '' || !$team['team_valid'] ? ' class="spielplus-missing"' : '')
                    . ' data-spielplus-internal-label>'
                    . $escape($team['team_id'] === '' ? 'Keine Zuordnung' : ($team['team_valid'] ? $team['internal_name'] : 'Mannschaft nicht verfügbar'))
                    . '</td><td' . ($names === [] ? ' class="spielplus-missing"' : '')
                    . ' data-spielplus-pitch-cell><ul class="list-unstyled mb-0" data-spielplus-pitch-list>';
                if ($names === []) {
                    $html .= '<li>Keine Zuordnung</li>';
                } else {
                    foreach ($names as $name) {
                        $html .= '<li>' . $escape($name) . '</li>';
                    }
                }
                $html .= '</ul></td><td><span data-spielplus-warmup-label>' . (int) $team['warmup']
                    . '</span> Min.</td><td' . ($team['duration'] === null ? ' class="spielplus-missing"' : '')
                    . ' data-spielplus-duration-cell><span data-spielplus-duration-label>' . ($team['duration'] === null ? '–' : (string) (int) $team['duration'])
                    . '</span> Min.</td><td><input class="form-check-input" type="checkbox" data-spielplus-team-select="'
                    . $escape($key) . '" aria-label="' . $escape('Alle Spiele ' . $team['age'] . ' – ' . $team['team'] . ' auswählen')
                    . '"></td><td><button class="btn btn-sm btn-outline-primary" type="button" data-spielplus-edit>'
                    . 'Bearbeiten</button><dialog aria-labelledby="' . $escape($key) . '_title" data-spielplus-dialog>'
                    . '<div class="dialog-header"><h2 class="h5 mb-0" id="' . $escape($key) . '_title">Mannschaft bearbeiten</h2></div>'
                    . '<div class="dialog-body"><p>' . $escape($team['age']) . ' – ' . $escape($team['team']) . '</p>'
                    . '<div class="mb-3"><label class="form-label" for="' . $escape($key) . '_internal">Mannschaft</label>'
                    . '<div class="input-group gap-2"><select class="form-select rounded" id="' . $escape($key) . '_internal" data-spielplus-internal>'
                    . '<option value="">Keine Zuordnung</option>';
                if ($team['team_id'] !== '' && !$team['team_valid']) {
                    $html .= '<option value="' . $escape($team['team_id']) . '" selected disabled>Mannschaft nicht verfügbar – bitte neu auswählen</option>';
                }
                foreach ($teams as $availableTeam) {
                    $id = (string) $availableTeam['id'];
                    $html .= '<option value="' . $escape($id) . '"' . ($id === $team['team_id'] ? ' selected' : '')
                        . '>' . $escape((string) $availableTeam['name']) . '</option>';
                }
                $html .= '</select><button class="btn btn-outline-success rounded" type="button" data-spielplus-create-team>'
                    . 'Mannschaft anlegen</button></div>'
                    . '<dialog aria-labelledby="' . $escape($key) . '_create_title" data-spielplus-create-dialog>'
                    . '<div class="dialog-header"><h2 class="h5 mb-0" id="' . $escape($key) . '_create_title">Mannschaft anlegen</h2></div>'
                    . '<div class="dialog-body"><label class="form-label" for="' . $escape($key) . '_new_team">Name</label>'
                    . '<input class="form-control" id="' . $escape($key) . '_new_team" type="text" maxlength="120" data-spielplus-new-team-name>'
                    . '<p class="text-danger mt-2 mb-0" role="alert" data-spielplus-create-error hidden></p></div>'
                    . '<div class="dialog-footer"><button type="button" class="btn btn-outline-secondary" data-spielplus-create-cancel>Abbrechen</button>'
                    . '<button type="button" class="btn btn-success" data-spielplus-create-save>Anlegen</button></div></dialog>';
                if ($team['team_id'] === '' && $team['legacy_name'] !== $team['team']) {
                    $html .= '<p class="form-text">Bisheriger Importname: ' . $escape($team['legacy_name']) . '</p>';
                }
                $html .= '</div><fieldset><legend class="fs-6">Plätze auswählen</legend>';
                foreach ($resources as $resource) {
                    if ($resource['type'] !== 'pitch') {
                        continue;
                    }
                    $id = (string) $resource['id'];
                    $inputId = $key . '_' . $id;
                    $html .= '<div class="form-check"><input class="form-check-input" type="checkbox" id="'
                        . $escape($inputId) . '" name="mapping[' . $escape($key) . '][]" value="' . $escape($id)
                        . '" data-spielplus-pitch-name="' . $escape((string) $resource['name']) . '"'
                        . (in_array($id, $selected, true) ? ' checked' : '') . '><label class="form-check-label" for="'
                        . $escape($inputId) . '">' . $escape((string) $resource['name']) . '</label></div>';
                }
                $html .= '</fieldset><div class="row g-2 mt-2"><div class="col-4 d-flex flex-column"><label class="form-label" for="'
                    . $escape($key) . '_warmup">Warm-Up (Min.)</label>'
                    . '<input class="form-control mt-auto" type="number" min="0" max="720" step="1" required id="' . $escape($key)
                    . '_warmup" data-spielplus-warmup value="' . (int) $team['warmup'] . '"></div>'
                    . '<div class="col-4 d-flex flex-column"><label class="form-label" for="' . $escape($key) . '_duration">Spieldauer inkl. Pausen (Min.)</label>'
                    . '<input class="form-control mt-auto" type="number" min="1" max="720" step="1" required id="' . $escape($key)
                    . '_duration" data-spielplus-duration value="' . ($team['duration'] === null ? '' : (string) (int) $team['duration']) . '"></div>'
                    . '<div class="col-4 d-flex flex-column"><label class="form-label" for="' . $escape($key) . '_total">Gesamtdauer (Min.)</label>'
                    . '<input class="form-control mt-auto" type="text" id="' . $escape($key) . '_total" data-spielplus-total readonly value="'
                    . ($team['duration'] === null ? '' : (string) ((int) $team['warmup'] + (int) $team['duration'])) . '"></div></div>'
                    . '<p class="text-danger mt-2 mb-0" role="alert" data-spielplus-error hidden></p></div>'
                    . '<div class="dialog-footer"><button type="button" class="btn btn-outline-secondary" data-spielplus-cancel>Abbrechen</button>'
                    . '<button type="button" class="btn btn-primary" data-spielplus-save>Speichern</button></div></dialog></td></tr>';
            }
            $html .= '</tbody></table></div>';
        }
        $html .= '<p>Wähle die Spiele aus, die importiert werden sollen.</p>'
            . '<fieldset class="mb-3"><legend class="fs-6">Spieltermine anzeigen</legend>'
            . '<div class="form-check"><input class="form-check-input" type="checkbox" id="spielplus-show-imported" data-spielplus-filter="imported">'
            . '<label class="form-check-label" for="spielplus-show-imported">Bereits importiert</label></div>'
            . '<div class="form-check"><input class="form-check-input" type="checkbox" id="spielplus-show-postponed" data-spielplus-filter="postponed">'
            . '<label class="form-check-label" for="spielplus-show-postponed">Spiel verlegt</label></div>'
            . '<div class="form-check"><input class="form-check-input" type="checkbox" id="spielplus-show-away" data-spielplus-filter="away">'
            . '<label class="form-check-label" for="spielplus-show-away">Nicht in Kaufering</label></div></fieldset>'
            . '<div class="table-responsive"><table class="table table-sm spielplus-hide-imported spielplus-hide-postponed spielplus-hide-away" data-spielplus-table><thead><tr>'
            . '<th><label><input class="form-check-input me-1" type="checkbox" data-spielplus-select-all> Alle</label></th>'
            . '<th>Datum</th><th>Anstoß</th><th>Heimmannschaft (SpielPlus)</th><th>Mannschaft</th>'
            . '<th>Gastmannschaft</th><th>Spielstätte</th><th>Ort</th><th>Spielkennung</th><th>Status</th><th>Belegung</th>'
            . '</tr></thead><tbody>';
        foreach ($rows as $index => $row) {
            $filterCategory = match ($row['status']) {
                'Bereits importiert' => 'imported',
                'Spiel verlegt' => 'postponed',
                'Nicht in Kaufering' => 'away',
                default => null,
            };
            $changed = $row['status'] === 'Geändert';
            $eligible = $row['status'] === 'Importieren' || $changed;
            $key = SpielplusImport::teamKey($row['Heimmannschaft'], $row['Mannschaftsart']);
            $team = $mapping[$key] ?? null;
            $assignedTeam = $team === null ? '–' : (($team['team_id'] ?? '') === ''
                ? 'Keine Zuordnung' : (!empty($team['team_valid']) ? $team['internal_name'] : 'Mannschaft nicht verfügbar'));
            $pitchOnly = isset($row['changes']['Plätze']) && count($row['changes']) === 1;
            $titleTruncated = !$pitchOnly && SpielplusImport::titleTruncated($row, $mapping[$key] ?? null);
            $names = [];
            foreach ($mapping[$key]['ids'] ?? [] as $id) {
                if (isset($pitchNames[$id])) {
                    $names[] = $pitchNames[$id];
                }
            }
            $missingPitches = $eligible && $names === [];
            $missingTeam = $eligible && ($team === null || ($team['team_id'] ?? '') === '' || empty($team['team_valid']));
            $checked = $eligible && ($selection === null || in_array((string) $index, $selection, true));
            $missingMapping = $missingTeam || $missingPitches;
            $color = !$eligible || ($checked && $missingMapping)
                ? 'spielplus-skipped' : ($changed ? 'spielplus-changed' : ($checked ? 'spielplus-selected' : 'spielplus-unselected'));
            $html .= '<tr class="' . $color . '"'
                . ($filterCategory !== null ? ' data-spielplus-category="' . $filterCategory . '"' : '')
                . ($eligible ? ' data-spielplus-preview-row="' . $escape($key) . '" data-spielplus-row-index="' . $escape((string) $index)
                    . '" data-spielplus-has-pitches="' . ($missingPitches ? '0' : '1')
                    . '" data-spielplus-has-team="' . ($missingTeam ? '0' : '1')
                    . '" data-spielplus-changed="' . ($changed ? '1' : '0') . '"' : '') . '>';
            $label = 'Spiel ' . $row['Heimmannschaft'] . ' / ' . $row['Gastmannschaft']
                . ' am ' . $row['Spieldatum'] . ' um ' . $row['Uhrzeit'] . ' importieren';
            $html .= '<td><input class="form-check-input" type="checkbox" name="selected_games[]" value="'
                . $escape((string) $index) . '" aria-label="' . $escape($label) . '" data-spielplus-game="' . $escape($key) . '"'
                . (!$eligible ? ' disabled' : ($checked ? ' checked' : ''))
                . '></td>';
            foreach (['Spieldatum', 'Uhrzeit', 'Heimmannschaft (SpielPlus)', 'Mannschaft', 'Gastmannschaft',
                'Spielstätte', 'Ort', 'Spielkennung', 'status'] as $field) {
                $value = $field === 'status' && $eligible
                    ? (!$checked ? '' : ($missingTeam && $missingPitches ? 'Mannschafts- und Platzzuordnung fehlen'
                        : ($missingTeam ? 'Mannschaftszuordnung fehlt' : ($missingPitches ? 'Platzzuordnung fehlt' : ''))))
                    : match ($field) {
                        'Heimmannschaft (SpielPlus)' => $row['Heimmannschaft'] . ' (' . $row['Mannschaftsart'] . ')',
                        'Mannschaft' => $assignedTeam,
                        default => $row[$field],
                    };
                $html .= '<td' . ($field === 'status' && $eligible ? ' data-spielplus-status' : '')
                    . ($field === 'Mannschaft' && $eligible ? ' data-spielplus-game-team' : '') . '>'
                    . $escape($value) . '</td>';
            }
            $booking = $row['booking_preview'] ?? SpielplusImport::bookingData($row, $mapping[$key] ?? null);
            $html .= '<td>';
            if ($booking !== null) {
                $html .= '<button class="btn btn-sm btn-outline-secondary" type="button" data-spielplus-toggle aria-expanded="false" aria-controls="spielplus-preview-' . $index . '">▾ Vorschau</button>'
                    . '</td></tr><tr id="spielplus-preview-' . $index . '" class="spielplus-booking-preview"'
                    . ($filterCategory !== null ? ' data-spielplus-category="' . $filterCategory . '"' : '') . ' hidden><td colspan="12">'
                    . '<div class="spielplus-preview-card' . ($changed ? ' spielplus-preview-card-changed' : '') . '"><div class="spielplus-preview-header">'
                    . '<p class="event-dialog-category">Spiel</p><h3 class="h5 mb-0 booking-title" data-spielplus-title>'
                    . $escape(SpielplusImport::displayTitle($booking)) . '</h3></div><div class="spielplus-preview-body">'
                    . '<p class="form-text mt-0" data-spielplus-truncated' . ($titleTruncated ? '' : ' hidden') . '>Der Mannschaftsname oder Gegner wurde gekürzt.</p>'
                    . ($eligible ? '' : '<p class="mb-2">Wird nicht importiert.</p>')
                    . '<dl class="spielplus-preview-details mb-0">'
                    . '<dt>Beginn</dt><dd data-spielplus-start>' . $escape((new \DateTimeImmutable($booking['starts_at']))->format('d.m.Y H:i')) . '</dd>'
                    . '<dt>Ende</dt><dd data-spielplus-end>' . $escape((new \DateTimeImmutable($booking['ends_at']))->format('d.m.Y H:i')) . '</dd>'
                    . '<dt>Anstoß</dt><dd>' . $escape($booking['game_start_time']) . ' Uhr</dd>'
                    . '<dt>Plätze</dt><dd data-spielplus-preview-pitches="' . $escape($key) . '">'
                    . $escape($names === [] ? 'Noch nicht zugeordnet' : implode(', ', $names)) . '</dd>'
                    . '</dl>';
                if ($changed) {
                    $html .= '<h4 class="h6 mt-3">Geänderte Daten</h4><dl class="spielplus-preview-details mb-0">';
                    foreach ($row['changes'] as $field => $difference) {
                        $html .= '<dt>' . $escape($field) . '</dt><dd>Alt: ' . $escape($difference['old'])
                            . '<br>Neu: ' . $escape($difference['new']) . '</dd>';
                    }
                    $html .= '</dl>';
                }
                $html .= '</div></div>';
            } else {
                $html .= 'Keine Vorschau möglich';
            }
            $html .= '</td></tr>';
        }
        $html .= '</tbody></table></div>';
        if ($mapping !== []) {
            $html .= '<button class="btn btn-primary" type="submit">Ausgewählte Spiele importieren oder aktualisieren</button>';
        }
        return $html . '</form></section>';
    }

    private static function mailFeedbackDialog(): string
    {
        return '<dialog id="mail-feedback-dialog" aria-labelledby="mail-feedback-title" aria-describedby="mail-feedback-message">
  <div class="dialog-body mail-feedback-body" role="status" aria-live="polite">
    <span class="mail-feedback-spinner" data-mail-feedback-spinner aria-hidden="true" hidden></span>
    <span class="mail-feedback-icon" data-mail-feedback-icon aria-hidden="true" hidden>✓</span>
    <h2 class="h5" id="mail-feedback-title" data-mail-feedback-title>Bitte warten</h2>
    <p id="mail-feedback-message" data-mail-feedback-message></p>
    <button class="btn btn-success" type="button" data-mail-feedback-ok hidden>OK</button>
  </div>
</dialog>';
    }

    private static function actionConfirmationDialog(): string
    {
        return '<dialog id="action-confirm-dialog" aria-labelledby="action-confirm-title">
  <div class="dialog-header"><h2 class="h5 mb-0" data-confirm-title>Aktion bestätigen</h2></div>
  <div class="dialog-body">
    <p class="mb-0" data-confirm-message></p>
    <div class="confirm-mail-summary mt-3" data-confirm-mail-summary aria-live="polite" hidden></div>
    <div class="mt-3" data-spielplus-cancel-wrap hidden>
      <label class="form-check">
        <input class="form-check-input" type="checkbox" data-spielplus-cancel-checkbox>
        <span class="form-check-label">Absage an die SpielPlus-verantwortliche Person melden</span>
      </label>
      <p class="form-text mb-0">Die Meldung wird für den nächsten Sammelversand vorgemerkt.</p>
    </div>
    <div class="mt-3" data-spielplus-approval-wrap hidden>
      <label class="form-check">
        <input class="form-check-input" type="checkbox" data-spielplus-approval-create>
        <span class="form-check-label">Spiel in SpielPlus anlegen oder aktualisieren</span>
      </label>
      <label class="form-check">
        <input class="form-check-input" type="checkbox" data-spielplus-approval-referee>
        <span class="form-check-label">Offiziellen Schiedsrichter ansetzen</span>
      </label>
      <p class="form-text mb-0">Die Auswahl wird für den nächsten Sammelversand vorgemerkt.</p>
    </div>
    <div class="mt-3" data-confirm-reason-wrap hidden>
      <label class="form-label" for="action-confirm-reason">Begründung (erforderlich)</label>
      <textarea class="form-control" id="action-confirm-reason" data-confirm-reason maxlength="500" rows="3"></textarea>
    </div>
  </div>
  <div class="dialog-footer">
    <button type="button" class="btn btn-outline-secondary" data-confirm-cancel>Abbrechen</button>
    <button type="button" class="btn btn-danger" data-confirm-submit>Bestätigen</button>
  </div>
</dialog>';
    }

    public static function calendar(
        ?array $user,
        string $csrf,
        array $resources,
        array $requests = [],
        bool $showAllRequests = false,
        int $requestPage = 1,
        int $requestTotal = 0,
        int $requestPageCount = 1,
        int $requestPageSize = 10,
        string $requestBaseUrl = '/',
        array $bookingTypes = [],
        array $changeRequests = [],
        array $assignedTeams = [],
        array $teamAppointments = [],
        int $teamPage = 1,
        int $teamTotal = 0,
        int $teamPageCount = 1,
        int $teamPageSize = 10,
        string $dashboardView = 'requests'
    ): string
    {
        $role = $user['role'] ?? '';
        $staff = in_array($role, ['admin', 'manager'], true);
        $isTrainer = $role === 'trainer';
        $bookingTypes = $bookingTypes === [] ? BookingTypeService::defaults() : $bookingTypes;
        $eventTypes = '';
        $activeTypes = [];
        foreach ($bookingTypes as $type) {
            if (!($type['is_active'] ?? true)) {
                continue;
            }
            $activeTypes[] = $type;
            if ($isTrainer && !($type['trainer_requestable'] ?? false)) {
                continue;
            }
            if (($type['code'] ?? '') === 'external' && !$staff && !$isTrainer) {
                continue;
            }
            $eventTypes .= '<option value="' . Security::escape((string) $type['code']) . '">'
                . Security::escape((string) $type['name']) . '</option>';
        }
        $createButton = $user !== null
            ? self::bookingCreateMenu(
                $staff ? 'Buchung anlegen' : 'Buchungsanfrage stellen',
                $isTrainer,
            )
            : '';
        $printButton = $user !== null
            ? '<button class="btn btn-outline-secondary calendar-print-button" id="calendar-print" type="button" data-calendar-print aria-label="Kabinenbelegung als PDF herunterladen" title="Kabinenbelegung als PDF herunterladen" hidden><svg class="calendar-print-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M7 3h7l4 4v14H7zM14 3v5h5M9 12h7M9 15h7M9 18h5"/></svg></button>'
            : '';
        $printView = $user !== null
            ? '<section class="calendar-print-view" data-calendar-print-view aria-label="Kabinenbelegung">'
                . '<div data-calendar-print-days></div></section>'
            : '';
        $printDialog = $user !== null
            ? '<dialog id="cabin-pdf-dialog" aria-labelledby="cabin-pdf-title">'
                . '<div class="dialog-header"><h2 class="h5 mb-0" id="cabin-pdf-title">PDF-Format wählen</h2>'
                . '<button type="button" class="btn-close" aria-label="Schließen" data-cabin-pdf-close></button></div>'
                . '<div class="dialog-body"><p>Wähle die Ausgabe für den angezeigten Zeitraum.</p>'
                . '<div class="d-flex flex-wrap gap-2">'
                . '<button type="button" class="btn btn-outline-primary" data-cabin-pdf-format="standard">Standard</button>'
                . '<button type="button" class="btn btn-outline-primary" data-cabin-pdf-format="tournament">Turnier</button>'
                . '</div><p class="small text-secondary mt-3 mb-0">Turnier: pro Tag und Kabine bis zu vier Belegungen je Seite in großer Schrift.</p></div>'
                . '<div class="dialog-footer"><button type="button" class="btn btn-outline-secondary" data-cabin-pdf-close>Abbrechen</button></div>'
                . '</dialog>'
            : '';

        $bookingDialog = $user === null ? '' : self::bookingDialog($user, $csrf, $eventTypes);
        $detailsDialog = self::eventDialog($user, $csrf);
        $bookingLegend = '';
        foreach ($activeTypes as $type) {
            $color = Security::escape((string) ($type['color_hex'] ?? BookingTypeService::palette()['black-light']['hex']));
            $bookingLegend .= '<span class="legend-item" style="--legend-color:' . $color . '">'
                . Security::escape((string) $type['name']) . '</span>';
        }
        $vehicleLegend = '';
        $vehicleColor = Security::escape(BookingTypeService::palette()['violet-light']['hex']);
        foreach ($resources as $resource) {
            if (($resource['type'] ?? '') !== 'bus') {
                continue;
            }
            $vehicleLegend .= '<span class="legend-item" style="--legend-color:' . $vehicleColor . '">'
                . Security::escape((string) $resource['name']) . '</span>';
        }
        $dashboardAvailable = in_array($user['role'] ?? '', ['admin', 'manager', 'trainer'], true);
        $dashboard = $dashboardAvailable
            ? self::dashboard(
                $user,
                $requests,
                $csrf,
                '',
                true,
                $showAllRequests,
                $requestPage,
                $requestTotal,
                $requestPageCount,
                $requestPageSize,
                $requestBaseUrl,
                $changeRequests,
                $assignedTeams,
                $teamAppointments,
                $teamPage,
                $teamTotal,
                $teamPageCount,
                $teamPageSize,
                $dashboardView
            )
            : '';
        $layoutClass = 'calendar-dashboard-layout' . ($dashboardAvailable ? ' has-dashboard' : '');
        $dashboardResizer = $dashboardAvailable
            ? '<div class="calendar-dashboard-resizer" data-dashboard-resizer role="separator"'
                . ' aria-orientation="vertical" aria-valuemin="35" aria-valuemax="85" aria-valuenow="75"'
                . ' aria-label="Aufteilung zwischen Belegungsplan und Buchungsanfragen ändern" tabindex="0"></div>'
            : '';

        return '<div class="' . $layoutClass . '" data-calendar-dashboard-layout>
<div class="calendar-main-content">
<div id="app-message" class="alert" role="status" hidden></div>
<section class="calendar-toolbar calendar-heading-toolbar">
  <div class="calendar-actions" id="calendar-actions">
    ' . $createButton . '
    ' . $printButton . '
  <details class="calendar-actions-menu" id="calendar-actions-menu">
    <summary class="btn btn-outline-secondary" aria-label="Ansicht einstellen" title="Ansicht einstellen">
      <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 7h3m4 0h9M4 17h9m4 0h3"/><circle cx="9" cy="7" r="2"/><circle cx="15" cy="17" r="2"/></svg><span class="calendar-actions-label">Ansicht</span>
    </summary>
    <div class="calendar-actions-panel" data-calendar-actions-panel>
      <section class="calendar-menu-group" data-calendar-resource-group>
        <fieldset class="calendar-option-group" id="calendar-resource-controls">
          <legend class="calendar-option-heading">Belegung</legend>
          <label class="calendar-option" data-calendar-menu-option><input type="radio" name="calendar-resource" value="pitch" data-calendar-resource="pitch" checked><span>Plätze</span></label>
          ' . ($user !== null ? '<label class="calendar-option" data-calendar-menu-option><input type="radio" name="calendar-resource" value="cabin" data-calendar-resource="cabin"><span>Kabinen</span></label>' : '') . '
          <label class="calendar-option" data-calendar-menu-option><input type="radio" name="calendar-resource" value="bus" data-calendar-resource="bus"><span>Fahrzeuge</span></label>
        </fieldset>
      </section>
      <section class="calendar-menu-group" data-calendar-view-group>
        <fieldset class="calendar-option-group" id="calendar-view-controls">
          <legend class="calendar-option-heading">Zeitraum</legend>
          <label class="calendar-option" data-calendar-menu-option><input type="radio" name="calendar-view" value="day" data-view="day" checked><span>Tag</span></label>
          <label class="calendar-option" data-calendar-menu-option><input type="radio" name="calendar-view" value="week" data-view="week"><span>Woche</span></label>
        </fieldset>
      </section>
    </div>
  </details>
  </div>
  <h1 class="calendar-print-heading"><img class="calendar-print-logo" src="/assets/images/vfl-fussball-logo-print.png" alt="VfL Kaufering Fußball 1948"><span>Kabinenbelegung</span></h1>
  <div class="calendar-navigation" role="group" aria-label="Kalenderdatum">
  <button id="calendar-prev" class="btn btn-outline-secondary" type="button" aria-label="Zurück">‹</button>
  <button id="calendar-date-picker" class="calendar-date-button" type="button" aria-haspopup="dialog" aria-label="Datum im Kalender auswählen">
    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M7 3v4m10-4v4M4 10h16M5 5h14a1 1 0 0 1 1 1v14H4V6a1 1 0 0 1 1-1Z"/></svg>
    <span class="calendar-date-label fw-semibold">
      <span class="calendar-date-reserve" aria-hidden="true">Mo 00.00.0000</span>
      <span id="calendar-range" aria-live="polite"></span>
    </span>
  </button>
  <button id="calendar-next" class="btn btn-outline-secondary" type="button" aria-label="Weiter">›</button>
  <button id="calendar-today" class="btn btn-outline-secondary" type="button">Heute</button>
  </div>
</section>
<section class="calendar-frame">
  <div data-calendar-view="pitch">
    <div id="pitch-day" class="resource-day-scroll"></div>
    <div id="pitch-week" class="resource-week-scroll" hidden></div>
  </div>
  <div data-calendar-view="bus" hidden>
    <div id="bus-day" class="resource-day-scroll"></div>
    <div id="bus-week" class="resource-week-scroll" hidden></div>
  </div>
  ' . ($user !== null ? '<div data-calendar-view="cabin" hidden>
    <div id="cabin-day" class="resource-day-scroll"></div>
    <div id="cabin-week" class="resource-week-scroll" hidden></div>
  </div>' : '') . '
  <div class="calendar-legend">
    <div class="calendar-legend-items" data-calendar-legend="pitch">' . $bookingLegend . '</div>
    <div class="calendar-legend-items" data-calendar-legend="bus" hidden>' . $vehicleLegend . '</div>
    ' . ($user !== null ? '<div class="calendar-legend-items" data-calendar-legend="cabin" hidden>' . $bookingLegend . '</div>' : '') . '
    <span class="legend-recurring"><span aria-hidden="true">↻</span> Regeltermin</span>
  </div>
</section>
' . $printView . '
</div>
' . $dashboardResizer . $dashboard . '
</div>
' . $printDialog . $bookingDialog . $detailsDialog . self::recurrenceScopeDialog();
    }

    private static function deletePeriodDialog(string $csrf): string
    {
        $scopeOptions = '<option value="all">Alle Termine</option>'
                . '<option value="manual">Manuell angelegte Termine</option>'
                . '<option value="spielplus">Importierte SpielPlus-Spiele</option>';
        return '<dialog id="delete-period-dialog" aria-labelledby="delete-period-title">
<form id="delete-period-form" method="post" action="/?action=booking-delete-period">
  <div class="dialog-header"><h2 class="h5 mb-0" id="delete-period-title">Termine löschen</h2></div>
  <div class="dialog-body">
    <input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">
    <input type="hidden" name="confirmed" value="">
    <div data-delete-period-fields>
      <div class="mb-3"><label class="form-label" for="delete-period-selection">Zu löschende Termine</label><select class="form-select" id="delete-period-selection" name="selection">' . $scopeOptions . '</select></div>
      <fieldset class="mb-3"><legend class="fs-6">Umfang</legend>
        <div class="form-check"><input class="form-check-input" id="delete-period-all-dates" name="all_dates" type="radio" value="1"><label class="form-check-label" for="delete-period-all-dates">Alle Termine dieser Art</label></div>
        <div class="form-check"><input class="form-check-input" id="delete-period-date-range" name="all_dates" type="radio" value="0" checked><label class="form-check-label" for="delete-period-date-range">Nur im Zeitraum</label></div>
      </fieldset>
      <div data-delete-period-range>
        <p>Maßgeblich ist der lokale Buchungsbeginn; beide Tage sind eingeschlossen. Serientermine außerhalb des Zeitraums bleiben erhalten.</p>
        <div class="row g-3">
          <div class="col-sm-6"><label class="form-label" for="delete-period-from">Von</label><input class="form-control" id="delete-period-from" name="from" type="date" required></div>
          <div class="col-sm-6"><label class="form-label" for="delete-period-until">Bis</label><input class="form-control" id="delete-period-until" name="until" type="date" required></div>
        </div>
      </div>
      <p class="form-text mt-2">Die Auswahl gilt auch für offene und abgeschlossene Anfragen.</p>
      <p class="text-danger mt-3 mb-0">Die Löschung ist dauerhaft. Es werden keine E-Mails versendet.</p>
    </div>
    <p class="mb-0" data-delete-period-confirmation hidden aria-live="polite"></p>
  </div>
  <div class="dialog-footer"><button class="btn btn-outline-secondary" type="button" data-delete-period-cancel>Abbrechen</button><button class="btn btn-danger" type="submit" data-delete-period-submit>Prüfen</button></div>
</form></dialog>';
    }

    private static function bookingCreateMenu(string $label, bool $isTrainer): string
    {
$bookingChoices = '';
foreach ([
    [
        'event_type' => 'training',
        'resource_mode' => 'pitch',
        'label' => $isTrainer ? 'Platz anfragen' : 'Platzbuchung',
    ],
    [
        'event_type' => 'bus',
        'resource_mode' => 'bus',
        'label' => $isTrainer ? 'Fahrzeug anfragen' : 'Fahrzeugbuchung',
    ],
] as $option) {
    $bookingChoices .= '<button type="button" class="booking-create-option" data-booking-option'
        . ' data-event-type="' . Security::escape($option['event_type']) . '"'
        . ' data-resource-mode="' . Security::escape($option['resource_mode']) . '">'
        . Security::escape($option['label']) . '</button>';
}

return '<details id="booking-create-menu" class="booking-create-menu">'
    . '<summary id="open-booking" class="btn btn-success" aria-label="' . Security::escape($label)
    . '" title="' . Security::escape($label) . '"><span class="booking-create-plus" aria-hidden="true">+</span>'
    . '<span class="booking-create-label" aria-hidden="true">' . ($isTrainer ? 'Anfrage' : 'Buchung') . '</span></summary>'
    . '<div class="booking-create-options" aria-label="Buchungsart auswählen">' . $bookingChoices . '</div>'
    . '</details>';
    }

    private static function bookingTeamOptions(array $teams): string
    {
        $options = '<option value="">Keine Mannschaft</option>';
        foreach ($teams as $team) {
            $options .= '<option value="' . (int) $team['id'] . '">' . Security::escape((string) $team['name']) . '</option>';
        }
        return $options;
    }

    private static function bookingDialog(array $user, string $csrf, string $eventTypes): string
    {
        $allowCabins = in_array($user['role'] ?? '', ['admin', 'manager'], true);
        $isTrainer = ($user['role'] ?? '') === 'trainer';
        $dialogTitle = $isTrainer ? 'Platzbelegung anfragen' : 'Platzbelegung anlegen';
        $assignedTeams = array_values(array_filter(
            ($isTrainer ? ($user['assigned_teams'] ?? []) : ($user['teams'] ?? [])),
            static fn(array $team): bool => (bool) $team['is_active']
        ));
        $profileTeams = array_values(array_filter(
            $user['assigned_teams'] ?? [],
            static fn(array $team): bool => (bool) $team['is_active']
        ));
        $teamOptions = self::bookingTeamOptions($assignedTeams);

        return '<dialog id="booking-dialog" aria-labelledby="booking-dialog-title">
<form id="booking-form" method="post" data-allow-cabins="' . ($allowCabins ? 'true' : 'false') . '" data-user-role="' . Security::escape($user['role'] ?? '') . '" data-team-count="' . count($assignedTeams) . '" data-user-team="' . Security::escape(count($profileTeams) === 1 ? (string) $profileTeams[0]['name'] : '') . '">
  <div class="dialog-header"><h2 id="booking-dialog-title" class="h5 mb-0">' . $dialogTitle . '</h2><button type="button" class="btn-close" aria-label="Schließen" data-dialog-close></button></div>
  <div class="dialog-body">
    <div class="alert alert-danger mb-0" data-booking-error role="alert" aria-live="assertive" hidden></div>
    <p class="alert alert-info mb-0" data-pending-change-notice hidden></p>
    <section class="alert alert-info mb-0" data-spielplus-confirm hidden>
      <h3 class="h6">SpielPlus-Rückfrage</h3>
      <p>Die Auswahl wird an die SpielPlus-verantwortliche Person übermittelt. Die E-Mail wird gesammelt zum nächsten Sammelzeitpunkt versendet.</p>
      <div class="form-check"><input class="form-check-input" id="spielplus-create" type="checkbox" name="spielplus_create" value="1" data-spielplus-create>
        <label class="form-check-label" for="spielplus-create">Spiel in SpielPlus anlegen</label></div>
      <div class="form-check"><input class="form-check-input" id="spielplus-referee" type="checkbox" name="official_referee" value="1" data-spielplus-referee>
        <label class="form-check-label" for="spielplus-referee">Offiziellen Schiedsrichter ansetzen</label></div>
      <div class="d-flex justify-content-end gap-2 mt-3">
        <button type="button" class="btn btn-outline-secondary" data-spielplus-cancel>Zurück</button>
        <button type="button" class="btn btn-success" data-spielplus-continue>Speichern</button>
      </div>
    </section>
    <input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">
    <input type="hidden" name="occurrence_id">
    <div class="row g-3">
      <input type="hidden" id="resource-mode" name="resource_mode" value="pitch">
      <div class="col-md-4" id="booking-event-type-choice"><label class="form-label" for="event-type-select">Kategorie</label><select class="form-select" id="event-type-select" name="event_type">' . $eventTypes . '<option value="bus" hidden>Fahrzeug</option></select></div>
      <div class="col-md-4" data-booking-team hidden><label class="form-label" for="booking-team">Mannschaft</label><select class="form-select" id="booking-team" name="team_id" disabled>' . $teamOptions . '</select></div>
      <div class="col-md-4" data-booking-opponent hidden><label class="form-label" for="booking-opponent">Gegner (optional)</label><input class="form-control" id="booking-opponent" name="opponent" maxlength="120" disabled></div>
      <div class="col-12"><label class="form-label" id="booking-title-label" for="event-title">Hinweis</label><textarea class="form-control" id="event-title" name="combined_title" maxlength="180" rows="1" required data-required-non-whitespace data-initial-value=""></textarea><input type="hidden" name="title"><input type="hidden" name="team_name"></div>
      <div class="col-12">' . self::bookingDateTimeFields('booking') . '</div>
      <div class="col-md-4" data-event-type-field="match" hidden>
        <label class="form-label" for="game-start-time">Anstoß</label>
        <div class="time-input-wrap" data-time-picker data-time-picker-align="left">
          <input class="form-control time-picker-input" id="game-start-time" name="game_start_time" type="text"
            inputmode="text" pattern="(?:[01][0-9]|2[0-3]):[0-5][0-9]" maxlength="5" placeholder="HH:MM"
            data-booking-time="game" data-game-start-time disabled>
          <button class="time-picker-trigger" type="button" aria-label="Uhrzeit auswählen"
            aria-haspopup="menu" aria-expanded="false" aria-controls="game-start-time-menu" data-time-picker-trigger>
            <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
          </button>
          <div class="time-picker-menu" id="game-start-time-menu" role="menu"
            aria-label="Uhrzeiten" hidden></div>
        </div>
      </div>
      <div class="col-12">
        <div id="resource-choices" class="resource-choices mt-2"></div>
      </div>
      <div class="col-12"><label class="form-label" for="private-notes">Interne Notiz (optional)</label><textarea class="form-control" id="private-notes" name="private_notes" maxlength="4000" rows="2"></textarea></div>
      <div class="col-12" id="recurrence-fields">
        <div class="row g-2">
          <div class="col-sm-4"><label class="form-label" for="frequency">Wiederholung</label><select class="form-select" id="frequency" name="frequency">
            <option value="none">Keine</option><option value="daily">Täglich</option><option value="weekly">Wöchentlich</option><option value="monthly">Monatlich</option><option value="yearly">Jährlich</option>
          </select></div>
          <div class="col-sm-4" data-recurrence-interval hidden><label class="form-label" for="interval">Alle …</label><input class="form-control" id="interval" name="interval" type="number" min="1" max="52" value="1"></div>
          <div class="col-sm-4" id="weekday-choices" hidden><label class="form-label" for="recurrence-weekday">Wochentag</label><input class="form-control" id="recurrence-weekday" type="text" readonly></div>
        </div>
        <div data-recurrence-options hidden>
          <p class="form-text mb-0" data-legacy-weekdays hidden></p>
          <div class="row g-2 mt-1">
            <div class="col-sm-4"><label class="form-label" for="limit-type">Serie beenden nach</label><select class="form-select" id="limit-type" name="limit_type"><option value="until">Enddatum</option><option value="count">Anzahl Termine</option></select></div>
            <div class="col-sm-4" data-recurrence-limit="until"><label class="form-label" for="until">Enddatum</label><input class="form-control" id="until" name="until" type="date"></div>
            <div class="col-sm-4" data-recurrence-limit="count" hidden><label class="form-label" for="count">Anzahl</label><input class="form-control" id="count" name="count" type="number" min="1" max="5000" value="10"></div>
            <div class="col-sm-4"><label class="form-label" for="recurrence-last-date">Letzter Termin</label><input class="form-control" id="recurrence-last-date" type="text" readonly aria-describedby="recurrence-preview-status"><div id="recurrence-preview-status" class="form-text" role="status" aria-live="polite"></div></div>
          </div>
        </div>
        <p class="small text-secondary mt-2 mb-0" data-edit-only hidden>Eine geänderte Wiederholung baut die Termine im gewählten Änderungsumfang neu auf. Nicht mehr enthaltene Termine werden entfernt.</p>
      </div>
      <input type="hidden" name="scope" value="one">
    </div>
  </div>
  <div class="dialog-footer"><button type="button" class="btn btn-outline-secondary" data-dialog-close data-booking-close>Abbrechen</button><button type="button" class="btn btn-success" data-request-approve hidden>Freigeben</button><button type="submit" class="btn btn-success" data-booking-submit>Speichern</button></div>
</form>
</dialog>';
    }

    private static function bookingDateTimeFields(string $prefix, string $startsAt = '', string $endsAt = ''): string
    {
        $dateId = Security::escape($prefix . '-date');
        $endDateId = Security::escape($prefix . '-end-date');
        $multiDay = $startsAt !== '' && $endsAt !== '' && substr($startsAt, 0, 10) !== substr($endsAt, 0, 10);
        $html = '<div data-booking-dates>'
            . '<label class="calendar-option mb-2">'
            . '<input class="form-check-input" type="checkbox" data-booking-multi-day'
            . ($multiDay ? ' checked' : '') . '><span>mehrtägig</span></label>'
            . '<div class="row g-2 booking-date-fields">'
            . '<div class="col-12 col-md-4 booking-date-field" data-booking-start-date-wrap>'
            . '<label class="form-label" for="' . $dateId . '">'
            . '<span data-booking-date-label-single>Datum</span>'
            . '<span data-booking-date-label-multi>Startdatum</span></label>'
            . '<input class="form-control" id="' . $dateId . '" type="date" data-booking-date value="'
            . Security::escape(substr($startsAt, 0, 10)) . '" required></div>';
        foreach ([
            ['part' => 'start', 'label' => 'Beginn', 'name' => 'starts_at', 'value' => $startsAt],
            ['part' => 'end', 'label' => 'Ende', 'name' => 'ends_at', 'value' => $endsAt],
        ] as $field) {
            if ($field['part'] === 'end') {
                $html .= '<div class="col-12 col-md-4 booking-date-field" data-booking-end-date-wrap'
                    . ($multiDay ? '' : ' hidden') . '>'
                    . '<label class="form-label" for="' . $endDateId . '">Enddatum</label>'
                    . '<input class="form-control" id="' . $endDateId . '" type="date" data-booking-end-date'
                    . ' value="' . Security::escape(substr($endsAt, 0, 10)) . '"'
                    . ($multiDay ? ' required' : ' disabled') . '></div>';
            }
            $id = Security::escape($prefix . '-' . $field['part'] . '-time');
            $html .= '<div class="col-12 col-md-4 booking-date-field" data-booking-time-wrap="' . $field['part'] . '"><label class="form-label" for="' . $id . '">'
                . $field['label'] . '</label>'
                . '<div class="time-input-wrap" data-time-picker>'
                . '<input class="form-control time-picker-input" id="' . $id . '" type="text" inputmode="text"'
                . ' pattern="(?:[01][0-9]|2[0-3]):[0-5][0-9]" maxlength="5" placeholder="HH:MM"'
                . ' data-booking-time="' . $field['part'] . '" value="'
                . Security::escape(substr($field['value'], 11, 5)) . '" required>'
                . '<button class="time-picker-trigger" type="button" aria-label="Uhrzeit auswählen"'
                . ' aria-haspopup="menu" aria-expanded="false" aria-controls="' . $id . '-menu" data-time-picker-trigger>'
                . '<svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>'
                . '</button><div class="time-picker-menu" id="' . $id . '-menu" role="menu"'
                . ' aria-label="Uhrzeiten" hidden></div></div></div>'
                . '<input type="hidden" name="' . $field['name'] . '" value="'
                . Security::escape($field['value']) . '">';
        }

        return $html . '</div></div>';
    }

    private static function eventDialog(?array $user, string $csrf): string
    {
        $cancel = in_array($user['role'] ?? '', ['admin', 'manager'], true)
            ? '<form method="post" action="/?action=booking-cancel" data-cancel-form data-confirm-action="delete"><input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '"><input type="hidden" name="assignment_id" value=""><input type="hidden" name="scope" value="one"><input type="hidden" name="spielplus_cancel" value="0"><button class="btn btn-outline-danger" type="submit">Löschen</button></form><form method="post" action="/?action=booking-cabin-cancel" data-cancel-cabin-form data-confirm-action="delete" hidden><input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '"><input type="hidden" name="occurrence_id" value=""><input type="hidden" name="cabin_id" value=""><input type="hidden" name="scope" value="one"><button class="btn btn-outline-danger" type="submit">Löschen</button></form>'
            : '';
        $edit = in_array($user['role'] ?? '', ['admin', 'manager'], true)
            ? '<button type="button" class="btn btn-outline-secondary" data-edit-event>Ändern</button>'
            : '';
        $ownText = ($user['role'] ?? '') === 'trainer'
            ? '<form id="own-text-form" method="post" action="/?action=booking-own-text" data-own-text-form'
                . ' hidden>'
                . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
                . '<input type="hidden" name="occurrence_id"><input type="hidden" name="original_title">'
                . '<input type="hidden" name="original_team_name"><input type="hidden" name="original_private_notes">'
                . '<input type="hidden" name="original_opponent"><input type="hidden" name="event_type">'
                . '<input type="hidden" name="structured_text" value="1"><input type="hidden" name="title">'
                . '<div class="mb-3"><label class="form-label" for="own-text-title">Hinweis</label>'
                . '<textarea class="form-control" id="own-text-title" name="combined_title" rows="1" maxlength="180" required data-required-non-whitespace></textarea></div>'
                . '<div class="mb-3"><label class="form-label" for="own-text-notes">Interne Notiz (optional)</label>'
                . '<textarea class="form-control" id="own-text-notes" name="private_notes" rows="2" maxlength="4000"></textarea></div>'
                . '<fieldset class="mb-3 own-cabin-labels" data-own-text-cabins hidden><legend class="form-label">Kabinen</legend>'
                . '<div data-own-text-cabin-rows></div></fieldset>'
                . '<div class="mb-3" data-own-text-scope hidden><label class="form-label" for="own-text-scope">Änderungsumfang</label>'
                . '<select class="form-select" id="own-text-scope" name="scope"><option value="one">Dieser Termin</option>'
                . '<option value="future">Dieser und zukünftige Termine</option><option value="all">Alle Termine der Serie</option></select></div>'
                . '</form>'
            : '';
        $ownTextButton = ($user['role'] ?? '') === 'trainer'
            ? '<button type="button" class="btn btn-outline-secondary" data-edit-own-text hidden>Texte ändern</button>'
                . '<button type="button" class="btn btn-outline-secondary" data-request-confirmed-change hidden>Änderung anfragen</button>'
                . '<form method="post" action="/?action=booking-own-cancel" data-own-cancel-form data-confirm-action="own-cancel" hidden>'
                . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
                . '<input type="hidden" name="occurrence_id"><button class="btn btn-outline-danger" type="submit">Stornieren</button></form>'
                . '<button class="btn btn-primary" type="submit" form="own-text-form" data-own-text-save hidden>Texte speichern</button>'
            : '';
        $requestActions = in_array($user['role'] ?? '', ['admin', 'manager'], true)
            ? '<form method="post" action="/?action=booking-approve" data-event-approve hidden>'
                . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
                . '<input type="hidden" name="assignment_id" value="">'
                . '<button class="btn btn-success" type="submit">Freigeben</button></form>'
                . '<form method="post" action="/?action=booking-reject" data-event-reject data-confirm-action="reject" hidden>'
                . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
                . '<input type="hidden" name="assignment_id" value="">'
                . '<input type="hidden" name="reason" value="">'
                . '<button class="btn btn-outline-danger" type="submit">Ablehnen</button></form>'
            : '';
        $privateDetails = $user !== null
            ? '<dt class="col-sm-4" data-event-notes-field>Interne Notiz</dt><dd class="col-sm-8 event-notes" data-event-notes-field data-event-notes></dd>'
            : '';
        return '        <dialog id="event-dialog" aria-labelledby="event-dialog-title">
          <div class="dialog-header"><div class="event-dialog-heading"><p class="event-dialog-category" data-event-type></p><h2 class="h5 mb-0 booking-title" id="event-dialog-title" data-event-title></h2></div><button type="button" class="btn-close" aria-label="Schließen" data-dialog-close></button></div>
          <div class="dialog-body">
            <p class="alert alert-danger" data-event-error role="alert" hidden></p>
            <dl class="row mb-0">
              <dt class="col-sm-4">Datum</dt><dd class="col-sm-8" data-event-date></dd>
              <dt class="col-sm-4">Uhrzeit</dt><dd class="col-sm-8" data-event-time></dd>
              <dt class="col-sm-4" data-game-start-time-field hidden>Anstoß</dt><dd class="col-sm-8" data-game-start-time-display hidden></dd>
              <dt class="col-sm-4" data-event-resource-label>Plätze</dt><dd class="col-sm-8" data-event-resources></dd>
              <dt class="col-sm-4" data-event-pitch-field>Kabinen</dt><dd class="col-sm-8 event-cabins" data-event-pitch-field data-event-cabins></dd>
              <dt class="col-sm-4">Status</dt><dd class="col-sm-8" data-event-status></dd>
      <dt class="col-sm-4" data-event-pitch-field>Wiederholung</dt><dd class="col-sm-8" data-event-pitch-field data-event-recurrence></dd>
      ' . $privateDetails . '
    </dl>' . $ownText . '
  </div>
  <div class="dialog-footer event-dialog-footer">' . $requestActions . $cancel . $edit . $ownTextButton . '<button type="button" class="btn btn-outline-secondary" data-dialog-close>Schließen</button></div>
</dialog>';
    }

    private static function recurrenceScopeDialog(): string
    {
        return '<dialog id="recurrence-scope-dialog" aria-labelledby="recurrence-scope-title">
  <div class="dialog-header"><h2 class="h5 mb-0" id="recurrence-scope-title">Regeltermin</h2><button type="button" class="btn-close" aria-label="Schließen" data-scope-cancel></button></div>
  <div class="dialog-body"><p data-scope-message>Dieser Termin gehört zu einer Regelterminserie. Auf welche Termine soll die Aktion angewendet werden?</p></div>
  <div class="dialog-footer">
    <button type="button" class="btn btn-outline-secondary" data-scope-cancel>Abbrechen</button>
    <button type="button" class="btn btn-outline-secondary" data-scope-choice="one">Einzeltermin</button>
    <button type="button" class="btn btn-danger" data-scope-choice="future">Ab diesem Termin</button>
  </div>
</dialog>';
    }

    public static function login(string $csrf, string $error = ''): string
    {
        return '<section class="panel-card mx-auto p-4" style="max-width:480px">
<h1 class="h3">Anmelden</h1><p class="text-secondary">Für interne Buchungen und Verwaltung.</p>
' . self::inlineError($error) . '
<form method="post" action="/?action=login">
  <input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">
  <div class="mb-3"><label class="form-label" for="identifier">E-Mail oder Benutzername</label><input class="form-control" id="identifier" name="identifier" type="text" autocomplete="username" required></div>
  <div class="mb-3"><label class="form-label" for="password">Passwort</label><input class="form-control" id="password" name="password" type="password" autocomplete="current-password" required></div>
    <div class="form-check mb-3"><input class="form-check-input" id="remember" name="remember" type="checkbox" value="1"><label class="form-check-label" for="remember">Angemeldet bleiben</label></div>
  <button class="btn btn-success w-100" type="submit">Anmelden</button>
</form>
<a class="btn btn-outline-secondary w-100 mt-2" href="/">Zurück</a>
<p class="mt-3 mb-0"><a href="/?page=forgot">Passwort vergessen?</a> · <a href="/?page=register">Registrieren</a></p>
<p class="mt-3 mb-0"><a href="/anleitung/">Online-Bedienungsanleitung</a></p></section>';
    }

    public static function register(string $csrf, array $input = [], array $suggestions = [], array $teams = []): string
    {
        $suggestionsHtml = '';
        if ($suggestions !== []) {
            $suggestionsHtml = '<div class="mt-2" aria-label="Benutzernamen-Vorschläge">Vorschläge: ';
            foreach ($suggestions as $suggestion) {
                $name = Security::escape($suggestion);
                $suggestionsHtml .= '<button type="button" class="btn btn-sm btn-outline-secondary me-1 mb-1" data-username-suggestion="' . $name . '">' . $name . '</button>';
            }
            $suggestionsHtml .= '</div>';
        }
        return '<section class="panel-card mx-auto p-4" style="max-width:480px">
<h1 class="h3">Registrieren</h1>
<p>Die Rolle wird bei der Freigabe vergeben. Anschließend erhältst du eine E-Mail, um dein Passwort einzurichten.</p>
<p><a href="/anleitung/registrierung/">Registrierungsprozess Schritt für Schritt</a></p>
<form method="post" action="/?action=register">
  <input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">
  <div class="mb-3"><label class="form-label" for="register-name">Name</label><input class="form-control" id="register-name" name="name" value="' . Security::escape($input['name'] ?? '') . '" maxlength="241" required></div>
  ' . self::teamChoices($teams, $input['team_ids'] ?? [], 'register-team') . '
  <div class="mb-3"><label class="form-label" for="register-email">E-Mail</label><input class="form-control" id="register-email" name="email" type="email" value="' . Security::escape($input['email'] ?? '') . '" maxlength="254" required></div>
  <div class="mb-3"><label class="form-label" for="register-username">Benutzername</label><input class="form-control" id="register-username" name="username" value="' . Security::escape($input['username'] ?? '') . '" minlength="3" maxlength="80" pattern="[A-Za-z0-9][A-Za-z0-9._\-]{2,79}" autocomplete="username" required><div class="form-text">3–80 Zeichen: Buchstaben, Zahlen, Punkt, Bindestrich oder Unterstrich.</div>' . $suggestionsHtml . '</div>
  <button class="btn btn-success w-100" type="submit">Registrieren</button>
</form><a class="btn btn-outline-secondary w-100 mt-2" href="/?page=login">Zurück zur Anmeldung</a></section>';
    }

    public static function registrations(array $requests, string $csrf, string $actorRole): string
    {
        $content = '<section class="panel-card p-4"><h1 class="h3">Registrierungen</h1>';
        if ($requests === []) {
            return $content . '<p>Keine offenen Registrierungen.</p></section>';
        }
        $content .= '<div class="table-responsive"><table class="table align-middle registration-table"><thead><tr>'
            . '<th scope="col">Name</th><th scope="col">E-Mail</th>'
            . '<th scope="col">Mannschaft</th><th scope="col">Benutzername</th><th scope="col">Benutzerrolle</th>'
            . '<th scope="col">Aktionen</th></tr></thead><tbody>';
        foreach ($requests as $request) {
            $id = (int) $request['id'];
            $role = (string) $request['requested_role'];
            $options = '';
            foreach (['trainer' => 'Trainer', 'manager' => 'Verwalter', 'admin' => 'Admin'] as $value => $label) {
                if ($value === 'admin' && $actorRole !== 'admin') {
                    continue;
                }
                $options .= '<option value="' . $value . '"' . ($role === $value ? ' selected' : '') . '>' . $label . '</option>';
            }
            $content .= '<tr><td data-label="Name">' . Security::escape((string) $request['name']) . '</td>'
                . '<td data-label="E-Mail">' . Security::escape((string) $request['email']) . '</td>'
                . '<td data-label="Mannschaft">' . Security::escape((string) ($request['team_name'] ?? '—')) . '</td>'
                . '<td data-label="Benutzername">' . Security::escape((string) $request['username']) . '</td>'
                . '<td data-label="Benutzerrolle"><label class="visually-hidden" for="registration-role-' . $id . '">Benutzerrolle für '
                . Security::escape((string) $request['username']) . '</label>'
                . '<select class="form-select registration-role-select" id="registration-role-' . $id . '" name="role" form="registration-approve-' . $id . '">' . $options . '</select>'
                . '</td><td class="registration-actions-cell" data-label="Aktionen"><div class="registration-actions">'
                . '<form method="post" action="/?action=registration-approve" id="registration-approve-' . $id . '">'
                . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
                . '<input type="hidden" name="id" value="' . $id . '">'
                . '<button class="btn btn-success" type="submit">Freigeben</button></form>'
                . '<form method="post" action="/?action=registration-reject">'
                . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
                . '<input type="hidden" name="id" value="' . $id . '">'
                . '<button class="btn btn-outline-danger" type="submit">Ablehnen</button></form></div></td></tr>';
        }
        return $content . '</tbody></table></div></section>';
    }

    public static function bookingMails(
        array $queued,
        array $history,
        int $page = 1,
        int $pendingMailCount = 0,
        string $csrf = '',
        array $spielplusQueued = [],
        array $spielplusHistory = ['items' => [], 'page' => 1, 'page_count' => 1]
    ): string
    {
        $queued = array_merge($queued, $spielplusQueued);
        $bookingHistoryTotal = (int) ($history['total']
            ?? max(count($history['items']), (((int) ($history['page_count'] ?? 1) - 1) * 25)
                + count($history['items'])));
        $spielplusHistoryTotal = (int) ($spielplusHistory['total']
            ?? max(count($spielplusHistory['items']), (((int) ($spielplusHistory['page_count'] ?? 1) - 1) * 25)
                + count($spielplusHistory['items'])));
        $sent = array_merge($history['items'], $spielplusHistory['items']);
        usort($sent, static fn(array $left, array $right): int =>
            strcmp((string) $right['sent_at'], (string) $left['sent_at']));
        $pageSize = 25;
        $pageCount = max(1, (int) ceil((count($queued) + $bookingHistoryTotal + $spielplusHistoryTotal) / $pageSize));
        $page = max(1, min($page, $pageCount));
        $mailRows = array_slice(array_merge($queued, $sent), ($page - 1) * $pageSize, $pageSize);
        $rowsHtml = '';
        foreach ($mailRows as $mailIndex => $mail) {
            $sentAt = trim((string) ($mail['sent_at'] ?? ''));
            $isSent = $sentAt !== '';
            $status = $isSent ? 'Versendet' : (string) ($mail['status'] ?? 'Vorgemerkt');
            $statusType = $isSent
                ? 'confirmed'
                : (str_contains(mb_strtolower($status), 'fehler') ? 'rejected' : 'pending');
            $statusLabel = $isSent
                ? 'Versendet'
                : (str_contains(mb_strtolower($status), 'erneut') ? 'Erneuter Versand vorgemerkt' : $status);
            $scheduledAt = trim((string) ($mail['scheduled_at'] ?? ''));
            $when = $isSent
                ? (new \DateTimeImmutable($sentAt, new \DateTimeZone('Europe/Berlin')))->format('d.m.Y, H:i')
                : ($scheduledAt !== '' ? 'Frühestens ' . $scheduledAt : '—');
            $recipientName = trim((string) ($mail['recipient_name'] ?? ''));
            $recipient = $recipientName === ''
                ? (string) ($mail['recipient_email'] ?? '')
                : $recipientName . ' · ' . (string) ($mail['recipient_email'] ?? '');
            $source = trim((string) ($mail['source'] ?? 'Buchung')) ?: 'Buchung';
            $previewId = 'mail-overview-preview-' . $page . '-' . $mailIndex;
            $rowsHtml .= '<tr class="mail-overview-row"><td data-label="Status" class="mail-overview-status">'
                . self::requestStatusIcon($statusType, $statusLabel)
                . '<span>' . Security::escape($statusLabel) . '</span></td>'
                . '<td data-label="Art">' . Security::escape($source) . '</td>'
                . '<td data-label="Empfänger">' . Security::escape($recipient) . '</td>'
                . '<td data-label="Betreff">' . Security::escape((string) ($mail['subject'] ?? '')) . '</td>'
                . '<td data-label="Zeitpunkt">' . Security::escape($when) . '</td>'
                . '<td data-label="Inhalt"><details class="mail-overview-details"><summary aria-controls="'
                . $previewId . '">Inhalt anzeigen</summary></details></td></tr>'
                . '<tr id="' . $previewId . '" class="mail-overview-content-row"><td colspan="6">'
                . '<div class="spielplus-preview-card mail-overview-preview"><div class="spielplus-preview-header">'
                . '<p class="event-dialog-category">' . Security::escape($source) . '</p><h3 class="h5 mb-0">'
                . Security::escape((string) ($mail['subject'] ?? '')) . '</h3></div>'
                . '<div class="spielplus-preview-body">' . self::mailBodyPreview((string) ($mail['body'] ?? ''))
                . '</div></div></td></tr>';
        }
        if ($rowsHtml === '') {
            $rowsHtml = '<tr><td colspan="6" class="text-center text-secondary py-4">Keine Mails vorhanden.</td></tr>';
        }
        $pagination = $pageCount <= 1 ? '' : '<nav class="request-pagination mail-overview-pagination" aria-label="Seitennavigation Mailversand">'
            . ($page > 1 ? '<a class="btn btn-sm btn-outline-secondary mail-overview-page-link"'
                . ' href="/?page=booking-mails&amp;mail_page=' . ($page - 1)
                . '" aria-label="Vorherige Seite" title="Vorherige Seite">'
                . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"'
                . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>'
                . '</a>' : '')
            . '<span aria-live="polite">Seite ' . $page . ' von ' . $pageCount . '</span>'
            . ($page < $pageCount ? '<a class="btn btn-sm btn-outline-secondary mail-overview-page-link"'
                . ' href="/?page=booking-mails&amp;mail_page=' . ($page + 1)
                . '" aria-label="Nächste Seite" title="Nächste Seite">'
                . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"'
                . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>'
                . '</a>' : '')
            . '</nav>';
        $sendButton = '<form method="post" action="/?action=booking-notifications-send" class="m-0" data-confirm-action="send-digest">'
            . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
            . '<button class="btn btn-outline-primary" type="submit" data-mail-send-button'
            . ($pendingMailCount === 0 ? ' disabled' : '') . '>'
            . 'Mails versenden (<span data-pending-mail-count>' . $pendingMailCount . '</span>)'
            . '</button></form>';
        return '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">'
            . '<h1 class="h3 mb-0">Mailversand</h1>' . $sendButton . '</div>'
            . '<section class="panel-card p-3"><h2 class="h5">Alle Mails</h2>'
            . '<p class="text-secondary">Vorgemerkte und versendete Buchungs- und SpielPlus-Mails. Persönliche Links werden nicht gespeichert.</p>'
            . '<div class="table-responsive"><table class="table table-hover align-middle mb-0">'
            . '<thead><tr><th scope="col">Status</th><th scope="col">Art</th><th scope="col">Empfänger</th>'
            . '<th scope="col">Betreff</th><th scope="col">Zeitpunkt</th><th scope="col">Inhalt</th></tr></thead>'
            . '<tbody>' . $rowsHtml . '</tbody></table></div>' . $pagination . '</section>';
    }

    private static function mailBodyPreview(string $body): string
    {
        $blocks = preg_split('/\R\s*\R/u', trim($body)) ?: [];
        $html = '';
        foreach ($blocks as $block) {
            $lines = array_values(array_filter(
                preg_split('/\R/u', trim($block)) ?: [],
                static fn(string $line): bool => trim($line) !== ''
            ));
            if ($lines === []) {
                continue;
            }

            $fields = [];
            foreach ($lines as $line) {
                if (!preg_match('/^([^:\r\n]+):\s*(.*)$/u', trim($line), $match)) {
                    $fields = [];
                    break;
                }
                $fields[] = [trim($match[1]), trim($match[2])];
            }

            if (count($fields) === count($lines)) {
                $fieldHtml = '';
                foreach ($fields as [$label, $value]) {
                    $fieldHtml .= '<dt>' . Security::escape($label) . '</dt><dd>' . Security::escape($value) . '</dd>';
                }
                $html .= '<dl class="spielplus-preview-details mb-3">' . $fieldHtml . '</dl>';
                continue;
            }

            $html .= '<p class="mail-preview-paragraph">'
                . nl2br(Security::escape(implode("\n", $lines))) . '</p>';
        }
        return $html;
    }

    public static function dashboard(
        ?array $user,
        array $requests,
        string $csrf,
        string $error = '',
        bool $embedded = false,
        bool $showAllRequests = false,
        int $requestPage = 1,
        int $requestTotal = 0,
        int $requestPageCount = 1,
        int $requestPageSize = 10,
        string $requestBaseUrl = '/',
        array $changeRequests = [],
        array $assignedTeams = [],
        array $teamAppointments = [],
        int $teamPage = 1,
        int $teamTotal = 0,
        int $teamPageCount = 1,
        int $teamPageSize = 10,
        string $dashboardView = 'requests'
    ): string
    {
        if ($user === null) {
            return '';
        }
        if ($assignedTeams !== [] && $dashboardView === 'teams') {
            return self::teamAppointmentsDashboard(
                $teamAppointments, $assignedTeams, $teamPage, $teamTotal, $teamPageCount,
                $teamPageSize, $requestBaseUrl
            );
        }

        $staff = in_array($user['role'], ['admin', 'manager'], true);
        $requestCreateButton = $user['role'] === 'trainer' && !$embedded
            ? self::bookingCreateMenu('Buchungsanfrage stellen', true)
            : '';
        $requestRows = [];
        foreach ($requests as $request) {
            $isSeriesSummary = (int) ($request['is_series_summary'] ?? 0) === 1;
            $pendingIds = array_values(array_filter(
                array_map('intval', explode(',', (string) ($request['pending_assignment_ids'] ?? ''))),
                static fn(int $id): bool => $id > 0
            ));
            $assignmentInputs = implode('', array_map(
                static fn(int $id): string => '<input type="hidden" name="assignment_ids[]" value="' . $id . '">',
                $pendingIds
            ));
            if ($isSeriesSummary) {
                $assignmentInputs = '<input type="hidden" name="request_scope" value="series">'
                    . '<input type="hidden" name="occurrence_id" value="' . (int) $request['occurrence_id'] . '">';
            }
            $date = Recurrence::fromDatabase($request['starts_at'])
                ->setTimezone(new \DateTimeZone('Europe/Berlin'))
                ->format('d.m.Y H:i');
            $end = Recurrence::fromDatabase($request['ends_at'])
                ->setTimezone(new \DateTimeZone('Europe/Berlin'))
                ->format($isSeriesSummary ? 'd.m.Y H:i' : 'H:i');
            $assignmentId = (int) $request['assignment_id'];
            $resourceType = $request['resource_type'] === 'bus' ? 'bus' : 'pitch';
            $occurrenceIds = implode(',', array_values(array_filter(
                array_map('intval', explode(',', (string) ($request['occurrence_ids'] ?? ''))),
                static fn(int $id): bool => $id > 0
            )));
            $heading = implode(' / ', array_filter([
                $request['team_name'] ?? '',
                ($request['event_type'] ?? '') === 'match' ? ($request['opponent'] ?? '') : '',
            ], static fn($value): bool => $value !== null && $value !== ''));
            $requestTitle = implode("\n", array_filter([$heading, $request['title']], static fn($value): bool => $value !== ''));
            $hasDetails = $staff || $request['assignment_status'] === 'pending'
                || trim((string) ($request['cabins'] ?? '')) !== ''
                || trim((string) ($request['private_notes'] ?? '')) !== ''
                || trim((string) ($request['rejection_reason'] ?? '')) !== '';
            $jumpAttributes = in_array($request['assignment_status'], ['pending', 'confirmed', 'rejected'], true)
                ? ' data-dashboard-jump'
                    . ' data-assignment-id="' . $assignmentId . '"'
                    . ' data-occurrence-id="' . (int) $request['occurrence_id'] . '"'
                    . ' data-resource-type="' . $resourceType . '"'
                    . ' data-status="' . Security::escape($request['assignment_status']) . '"'
                    . ' data-start="' . Security::escape(Recurrence::fromDatabase($request['target_starts_at'] ?? $request['starts_at'])->format(DATE_ATOM)) . '"'
                    . ' title="Im Kalender anzeigen"'
                : '';
            $headerTag = $jumpAttributes !== '' ? 'button' : 'div';
            $requestRow = '<article class="request-row" data-group-id="' . (int) ($request['group_id'] ?? 0)
                . '" data-occurrence-ids="' . Security::escape($occurrenceIds)
                . '" data-request-key="booking-' . (int) $request['occurrence_id'] . '">'
                . '<' . $headerTag . ' class="request-summary" data-request-summary'
                . ($headerTag === 'button' ? ' type="button"' : '') . $jumpAttributes . '>'
                . ($jumpAttributes !== '' ? '<span class="visually-hidden">Im Kalender anzeigen: </span>' : '')
                . self::requestStatusIcon($request['assignment_status'], self::statusLabel($request['assignment_status']))
                . '<span class="request-summary-text"><strong class="request-summary-title">'
                . Security::escape($requestTitle) . '</strong><span class="request-summary-date">'
                . Security::escape($date . '–' . $end . ' · ' . $request['resource_names']
                    . ($isSeriesSummary ? ' · ' . (int) $request['occurrence_count'] . ' Serientermine' : ''))
                . '</span></span></' . $headerTag . '>';
            $requestBody = '<div class="request-row-layout"><div class="request-row-content">';
            if (trim((string) ($request['cabins'] ?? '')) !== '') {
                $requestBody .= '<div class="request-details">Kabine: '
                    . Security::escape($request['cabins']) . '</div>';
            }
            if ($staff) {
                $requestBody .= '<div class="small text-secondary">Anfrage von ' . Security::escape($request['requester_name'] ?? 'Verwalter') . '</div>';
            }
            if (trim((string) ($request['private_notes'] ?? '')) !== '') {
                $requestBody .= '<div class="request-details small">Interne Notiz: '
                    . Security::escape($request['private_notes']) . '</div>';
            }
            if (($request['rejection_reason'] ?? '') !== '') {
                $requestBody .= '<div class="small text-danger">Begründung: ' . Security::escape($request['rejection_reason']) . '</div>';
            }
            $requestBody .= '</div><div class="request-row-actions">';

            if ($staff && $request['assignment_status'] === 'pending') {
                $requestBody .= '<button class="btn btn-sm btn-success" type="button" data-request-approve'
                    . ' data-occurrence-id="' . (int) $request['occurrence_id'] . '"'
                    . ($isSeriesSummary ? ' data-request-series="true"' : '') . '>Freigeben</button>'
                    . '<form method="post" action="/?action=booking-reject" data-confirm-action="reject"><input type="hidden" name="_csrf" value="'
                    . Security::escape($csrf) . '">' . $assignmentInputs
                    . '<input type="hidden" name="reason" value=""><button class="btn btn-sm btn-outline-danger"'
                    . ' type="submit">Ablehnen</button></form>';
            } elseif (!$staff && $request['assignment_status'] === 'pending') {
                $requestBody .= '<button type="button" class="btn btn-sm btn-outline-secondary" data-request-edit'
                    . ' data-occurrence-id="' . (int) $request['occurrence_id'] . '"'
                    . ($isSeriesSummary ? ' data-request-series="true"' : '') . '>Ändern</button>'
                    . '<form method="post" action="/?action=booking-delete" data-confirm-action="delete"><input type="hidden" name="_csrf" value="'
                    . Security::escape($csrf) . '">' . $assignmentInputs
                    . '<button class="btn btn-sm btn-outline-danger" type="submit">Löschen</button></form>';
            }
            $requestRows[] = [
                'html' => $requestRow . ($hasDetails
                    ? '<div class="request-row-details">' . $requestBody
                        . '</div></div></div>'
                    : '') . self::requestCalendarButton($jumpAttributes, $requestTitle) . '</article>',
                'occurrence_ids' => array_map('intval', explode(',', $occurrenceIds)),
            ];
        }

        $changeRowsByOccurrence = [];
        foreach ($changeRequests as $change) {
            $original = $change['original'];
            $status = match ($change['status']) {
                'approved' => 'Freigegeben', 'rejected' => 'Abgelehnt', default => 'Offen',
            };
            $date = $original === null ? 'Termin nicht mehr vorhanden'
                : Recurrence::fromDatabase($original['starts_at'])
                    ->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i')
                    . '–' . Recurrence::fromDatabase($original['ends_at'])
                        ->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('H:i');
            $payload = $change['payload'];
            $displayTeamName = array_key_exists('team_name', $payload)
                ? $payload['team_name'] : $change['team_name'];
            $displayOpponent = array_key_exists('opponent', $payload)
                ? $payload['opponent'] : $change['opponent'];
            $displayTitle = $change['title'] ?? $payload['original_title'] ?? 'Termin nicht mehr vorhanden';
            $scope = match ($change['scope']) {
                'future' => 'Dieser und zukünftige Termine', 'all' => 'Alle Serientermine', default => 'Einzelner Termin',
            };
            $requestedStart = Recurrence::parseLocalDateTime((string) $payload['starts_at']);
            $requestedResourceType = ($payload['event_type'] ?? '') === 'bus' ? 'bus' : 'pitch';
            $isCancellationRequest = $change['kind'] === 'cancel';
            $changeProposalAttribute = !$isCancellationRequest && $change['status'] === 'pending'
                ? ' data-change-proposal="true"'
                : '';
            $changeRequestLabel = $isCancellationRequest ? 'Stornierungsanfrage' : 'Änderungsanfrage';
            $changeTitle = implode("\n", array_filter([
                implode(' / ', array_filter([
                    $displayTeamName ?? '',
                    ($payload['event_type'] ?? $change['original_event_type']) === 'match'
                        ? ($displayOpponent ?? '') : '',
                ])),
                $displayTitle,
            ]));
            $changeJump = $change['occurrence_id'] === null ? ''
                : ' data-dashboard-jump'
                    . $changeProposalAttribute
                    . ' data-occurrence-id="' . (int) $change['occurrence_id'] . '"'
                    . ' data-resource-type="' . $requestedResourceType . '"'
                    . ' data-start="' . Security::escape($requestedStart->format(DATE_ATOM)) . '"'
                    . ' title="Im Kalender anzeigen"';
            $changeRow = '<article class="request-row request-row-change" data-change-occurrence-id="'
                . (int) $change['occurrence_id'] . '" data-request-key="change-' . (int) $change['id'] . '">'
                . '<button type="button" class="request-summary" data-request-summary'
                . $changeJump . ($changeJump !== '' ? '><span class="visually-hidden">Im Kalender anzeigen: </span>' : '>')
                . self::requestStatusIcon($change['status'], $status)
                . '<span class="request-summary-text"><strong class="request-summary-title">'
                . $changeRequestLabel . ': ' . Security::escape($changeTitle)
                . '</strong><span class="request-summary-date">'
                . Security::escape('Gewünscht: ' . $requestedStart->format('d.m.Y H:i') . ' · ' . implode(', ', $change['resource_names']))
                . '</span></span></button>'
                . '<div class="request-row-details">'
                . '<div class="request-row-layout"><div class="request-row-content">'
                . '<span class="request-details">Bisher: ' . Security::escape($date) . ' · '
                . Security::escape($change['original_type_name']) . ' · '
                . Security::escape(implode(', ', $change['original_resource_names'])) . ' · '
                . Security::escape($scope) . ' (' . count($change['snapshot']['occurrences']) . ' Termine)</span>';
            if ($staff) {
                $changeRow .= '<span class="small text-secondary">Anfrage von '
                    . Security::escape($change['requester_name'] ?? 'Unbekannt') . '</span>';
            }
            if ($isCancellationRequest) {
                $changeRow .= '<span class="request-details small">Das Spiel soll storniert werden.</span>';
            } else {
                $proposedTeamName = $displayTeamName;
                $proposedOpponent = $displayOpponent;
                $requestedStartDate = Recurrence::parseLocalDateTime((string) $payload['starts_at']);
                $requestedEndDate = Recurrence::parseLocalDateTime((string) $payload['ends_at']);
                $requestedEnd = ($requestedStartDate->format('Y-m-d') !== $requestedEndDate->format('Y-m-d')
                    ? $requestedEndDate->format('d.m.Y ') : '')
                    . $requestedEndDate->format('H:i');
                $changeRow .= '<span class="request-details small">Gewünschtes Ende: '
                    . Security::escape($requestedEnd)
                    . ' · Kategorie: ' . Security::escape($change['proposed_type_name'])
                    . ($proposedTeamName !== $change['team_name']
                        ? ' · Mannschaft: ' . Security::escape((string) ($proposedTeamName ?? ''))
                        : '')
                    . ($proposedOpponent !== $change['opponent']
                        ? ' · Gegner: ' . Security::escape((string) ($proposedOpponent ?? ''))
                        : '')
                    . ' · Wiederholung: ' . Security::escape((string) ($payload['frequency'] ?? 'none'))
                    . (($payload['frequency'] ?? 'none') !== 'none'
                        ? ', Intervall ' . (int) ($payload['interval'] ?? 1)
                            . (($payload['limit_type'] ?? '') === 'count'
                                ? ', ' . (int) ($payload['count'] ?? 0) . ' Termine'
                                : ', bis ' . Security::escape(
                                    Recurrence::parseLocalDateTime((string) ($payload['until'] ?? '') . 'T00:00')
                                        ->format('d.m.Y')
                                ))
                        : '')
                    . '</span>';
                if (isset($payload['proposed_count'])) {
                    $firstStart = Recurrence::parseLocalDateTime((string) $payload['first_start']);
                    $changeRow .= '<span class="small text-secondary">Nach der Änderung: '
                        . (int) $payload['proposed_count'] . ' Termine'
                        . ($firstStart != $requestedStartDate
                            ? ', erster Termin: ' . Security::escape($firstStart->format('d.m.Y H:i')) : '')
                        . ', letzter Termin: '
                        . Security::escape(Recurrence::parseLocalDateTime((string) $payload['last_start'])->format('d.m.Y H:i'))
                        . '</span>';
                }
            }
            if (($change['rejection_reason'] ?? '') !== '') {
                $changeRow .= '<div class="small text-danger">Begründung: '
                    . Security::escape($change['rejection_reason']) . '</div>';
            }
            $changeRow .= '</div><div class="request-row-actions">';
            if ($staff && $change['status'] === 'pending') {
                $common = '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
                    . '<input type="hidden" name="request_id" value="' . (int) $change['id'] . '">'
                    . '<input type="hidden" name="version" value="' . Security::escape($change['version']) . '">';
                $payload = $change['payload'];
                $approvalTeamName = array_key_exists('team_name', $payload)
                    ? $payload['team_name'] : $change['team_name'];
                $approvalOpponent = array_key_exists('opponent', $payload)
                    ? $payload['opponent'] : $change['opponent'];
                $changeRow .= '<form method="post" action="/?action=booking-change-decision"'
                    . ' data-confirm-action="approval" data-spielplus-approval'
                    . ' data-request-kind="' . Security::escape($change['kind']) . '"'
                    . ' data-event-type="' . Security::escape((string) ($payload['event_type'] ?? $change['original_event_type'] ?? '')) . '"'
                    . ' data-original-event-type="' . Security::escape((string) ($change['original_event_type'] ?? '')) . '"'
                    . ' data-team-name="' . Security::escape((string) ($approvalTeamName ?? '')) . '"'
                    . ' data-original-team-name="' . Security::escape((string) ($change['team_name'] ?? '')) . '"'
                    . ' data-opponent="' . Security::escape((string) ($approvalOpponent ?? '')) . '"'
                    . ' data-original-opponent="' . Security::escape((string) ($change['opponent'] ?? '')) . '">'
                    . $common
                    . '<input type="hidden" name="spielplus_create" value="0">'
                    . '<input type="hidden" name="official_referee" value="0">'
                    . '<input type="hidden" name="spielplus_cancel" value="0">'
                    . '<input type="hidden" name="decision" value="approve">'
                    . '<button class="btn btn-sm btn-success" type="submit">Freigeben</button></form>'
                    . '<form method="post" action="/?action=booking-change-decision" data-confirm-action="reject">'
                    . $common . '<input type="hidden" name="decision" value="reject"><input type="hidden" name="reason">'
                    . '<button class="btn btn-sm btn-outline-danger" type="submit">Ablehnen</button></form>';
            } elseif (!$staff && $change['status'] === 'pending'
                && (int) ($change['requester_id'] ?? 0) === (int) $user['id']) {
                $changeRow .= '<form method="post" action="/?action=booking-change-delete" data-confirm-action="delete">'
                    . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
                    . '<input type="hidden" name="request_id" value="' . (int) $change['id'] . '">'
                    . '<input type="hidden" name="version" value="' . Security::escape($change['version']) . '">'
                    . '<button class="btn btn-sm btn-outline-danger" type="submit">Löschen</button></form>';
            }
            $changeRow .= '</div></div></div>'
                . self::requestCalendarButton($changeJump, $changeRequestLabel . ' ' . $changeTitle) . '</article>';
            $changeRowsByOccurrence[(int) $change['occurrence_id']][] = $changeRow;
        }

        $rows = '';
        foreach ($requestRows as $requestRow) {
            $rows .= $requestRow['html'];
            foreach (array_keys($changeRowsByOccurrence) as $occurrenceId) {
                if (!in_array($occurrenceId, $requestRow['occurrence_ids'], true)) {
                    continue;
                }
                $rows .= implode('', $changeRowsByOccurrence[$occurrenceId]);
                unset($changeRowsByOccurrence[$occurrenceId]);
            }
        }
        $unmatchedChangeRows = '';
        foreach ($changeRowsByOccurrence as $occurrenceRows) {
            $unmatchedChangeRows .= implode('', $occurrenceRows);
        }
        $changeSection = $unmatchedChangeRows === '' ? ''
            : '<section class="mb-3"><h3 class="h6">Weitere Änderungs- und Stornierungsanfragen</h3>'
                . $unmatchedChangeRows . '</section>';

        $empty = $showAllRequests
            ? 'Es gibt keine Buchungsanfragen.'
            : ($staff ? 'Es gibt keine offenen Buchungsanfragen.' : 'Du hast keine offenen Buchungsanfragen.');
        $description = $showAllRequests
            ? ''
            : 'Offene Buchungs-, Änderungs- und Stornierungsanfragen' . ($staff ? ' zur Freigabe.' : '.');
        $requestQueryPrefix = $requestBaseUrl . (str_contains($requestBaseUrl, '?') ? '&' : '?');
        $requestViewUrl = $requestQueryPrefix . 'dashboard_view=requests';
        $teamViewUrl = $requestQueryPrefix . 'dashboard_view=teams';
        $requestQueryPrefix = $requestViewUrl . '&';
        $toggleUrl = $showAllRequests
            ? $requestViewUrl
            : $requestQueryPrefix . 'requests=all';
        $toggleLabel = $showAllRequests ? 'Nur offene Anfragen' : 'Alle Anfragen anzeigen';
        $pagination = '';
        if ($requestTotal > $requestPageSize) {
            $pageQuery = $showAllRequests ? 'requests=all&' : '';
            $previous = $requestQueryPrefix . $pageQuery . 'requests_page=' . max(1, $requestPage - 1);
            $next = $requestQueryPrefix . $pageQuery . 'requests_page=' . min($requestPageCount, $requestPage + 1);
            $pagination = '<nav class="request-pagination" aria-label="Seitennavigation Buchungsanfragen">'
                . '<a class="btn btn-sm btn-outline-secondary' . ($requestPage <= 1 ? ' disabled' : '')
                . '" href="' . Security::escape($previous) . '"' . ($requestPage <= 1 ? ' aria-disabled="true" tabindex="-1"' : '') . '>Zurück</a>'
                . '<span aria-live="polite">Seite ' . $requestPage . ' von ' . $requestPageCount . '</span>'
                . '<a class="btn btn-sm btn-outline-secondary' . ($requestPage >= $requestPageCount ? ' disabled' : '')
                . '" href="' . Security::escape($next) . '"' . ($requestPage >= $requestPageCount ? ' aria-disabled="true" tabindex="-1"' : '') . '>Weiter</a>'
                . '</nav>';
        }

        return '<aside id="request-dashboard" class="panel-card calendar-dashboard-panel p-3"'
            . ($embedded ? ' data-request-dashboard' : '') . '>
<h2 class="h4">Buchungsanfragen</h2>' . ($description !== ''
                ? '<p class="text-secondary">' . $description . '</p>'
                : '') . '
' . self::inlineError($error) . '
<div class="request-list-controls">' . $requestCreateButton
            . '<a class="btn btn-sm btn-outline-secondary" href="' . Security::escape($toggleUrl) . '">'
            . $toggleLabel . '</a>'
            . ($assignedTeams !== []
                ? '<a class="btn btn-sm btn-outline-secondary" href="' . Security::escape($teamViewUrl) . '">Mannschaftstermine</a>'
                : '')
            . ($requestTotal > 0
                ? '<span class="small text-secondary">' . (($requestPage - 1) * $requestPageSize + 1)
                    . '–' . min($requestPage * $requestPageSize, $requestTotal) . ' von ' . $requestTotal . '</span>'
                : '')
            . '</div>
<div id="request-list">' . ($rows !== '' ? $rows : '<p class="mb-0">' . $empty . '</p>') . '</div>
' . $changeSection . '
' . $pagination . '
' . ($embedded ? '' : '<p class="mt-3 mb-0"><a class="btn btn-outline-secondary" href="/">Belegungsplan</a></p>') . '</aside>';
    }

    private static function teamAppointmentsDashboard(
        array $appointments,
        array $assignedTeams,
        int $page,
        int $total,
        int $pageCount,
        int $pageSize,
        string $baseUrl
    ): string {
        $queryPrefix = $baseUrl . (str_contains($baseUrl, '?') ? '&' : '?');
        $requestUrl = $queryPrefix . 'dashboard_view=requests';
        $teams = implode(', ', array_map(
            static fn(array $team): string => (string) $team['name'],
            $assignedTeams
        ));
        $rows = '';
        foreach ($appointments as $appointment) {
            $start = Recurrence::fromDatabase($appointment['starts_at'])
                ->setTimezone(new \DateTimeZone('Europe/Berlin'));
            $end = Recurrence::fromDatabase($appointment['ends_at'])
                ->setTimezone(new \DateTimeZone('Europe/Berlin'));
            $heading = implode(' / ', array_filter([
                $appointment['type_name'],
                $appointment['team_name'] ?? '',
                ($appointment['event_type'] ?? '') === 'match' ? ($appointment['opponent'] ?? '') : '',
            ], static fn($value): bool => $value !== null && $value !== ''));
            $title = implode("\n", array_filter(
                [$heading, $appointment['title'] ?? ''],
                static fn($value): bool => $value !== ''
            ));
            $status = in_array($appointment['appointment_status'] ?? '', ['pending', 'confirmed'], true)
                ? $appointment['appointment_status']
                : 'confirmed';
            $resourceType = in_array($appointment['resource_type'] ?? '', ['pitch', 'bus', 'cabin'], true)
                ? $appointment['resource_type']
                : 'pitch';
            $jump = ' data-dashboard-jump data-occurrence-id="' . (int) $appointment['occurrence_id'] . '"'
                . ' data-resource-type="' . $resourceType . '"'
                . ' data-status="' . $status . '"'
                . ' data-start="' . Security::escape($start->format(DATE_ATOM)) . '"'
                . ' title="Im Kalender anzeigen"';
            $rows .= '<article class="request-row" data-group-id="' . (int) $appointment['group_id']
                . '" data-occurrence-ids="' . (int) $appointment['occurrence_id'] . '">'
                . '<button type="button" class="request-summary"' . $jump . '>'
                . '<span class="visually-hidden">Im Kalender anzeigen: </span>'
                . self::requestStatusIcon($status, self::statusLabel($status))
                . '<span class="request-summary-text"><strong class="request-summary-title">'
                . Security::escape($title) . '</strong><span class="request-summary-date">'
                . Security::escape($start->format('d.m.Y H:i') . '–' . $end->format('H:i')
                    . ' · ' . $appointment['resource_names'])
                . '</span></span></button></article>';
        }

        $pagination = $pageCount <= 1 ? '' : '<nav class="request-pagination" aria-label="Seitennavigation Mannschaftstermine">'
            . '<a class="btn btn-sm btn-outline-secondary' . ($page <= 1 ? ' disabled' : '')
            . '" href="' . Security::escape($queryPrefix . 'dashboard_view=teams&team_page=' . max(1, $page - 1))
            . '"' . ($page <= 1 ? ' aria-disabled="true" tabindex="-1"' : '') . '>Zurück</a>'
            . '<span aria-live="polite">Seite ' . $page . ' von ' . $pageCount . '</span>'
            . '<a class="btn btn-sm btn-outline-secondary' . ($page >= $pageCount ? ' disabled' : '')
            . '" href="' . Security::escape($queryPrefix . 'dashboard_view=teams&team_page=' . min($pageCount, $page + 1))
            . '"' . ($page >= $pageCount ? ' aria-disabled="true" tabindex="-1"' : '') . '>Weiter</a></nav>';

        return '<aside id="request-dashboard" class="panel-card calendar-dashboard-panel p-3">'
            . '<h2 class="h4">Termine meiner Mannschaften</h2>'
            . '<p class="text-secondary">Mannschaften: ' . Security::escape($teams) . '</p>'
            . '<div class="request-list-controls"><a class="btn btn-sm btn-outline-secondary" href="'
            . Security::escape($requestUrl) . '">Buchungsanfragen</a>'
            . ($total > 0
                ? '<span class="small text-secondary">' . (($page - 1) * $pageSize + 1)
                    . '–' . min($page * $pageSize, $total) . ' von ' . $total . '</span>'
                : '')
            . '</div><div id="request-list">'
            . ($rows !== '' ? $rows : '<p class="mb-0">Für deine Mannschaften sind keine Termine vorhanden.</p>')
            . '</div>' . $pagination . '</aside>';
    }

    private static function teamChoices(array $teams, array $selected, string $prefix): string
    {
        $selected = array_map('intval', $selected);
        $html = '<fieldset class="mb-3"><legend class="form-label fs-6">Mannschaften (optional)</legend>';
        foreach ($teams as $team) {
            $id = (int) $team['id'];
            $html .= '<div class="form-check"><input class="form-check-input" type="checkbox" name="team_ids[]" value="'
                . $id . '" id="' . $prefix . '-' . $id . '"'
                . (in_array($id, $selected, true) ? ' checked' : '') . '><label class="form-check-label" for="'
                . $prefix . '-' . $id . '">' . Security::escape((string) $team['name'])
                . (!(bool) $team['is_active'] ? ' (inaktiv)' : '') . '</label></div>';
        }
        return $html . ($teams === [] ? '<p class="form-text">Es sind keine Mannschaften vorhanden.</p>' : '') . '</fieldset>';
    }

    private static function teamUserChoices(array $users, string $prefix, array $selected = []): string
    {
        $selected = array_map('intval', $selected);
        $html = '<fieldset class="mb-3" data-team-user-picker><legend class="form-label fs-6">Zugeordnete Personen</legend>'
            . '<div data-team-user-controls hidden><label class="form-label" for="' . $prefix . '-search">Person suchen</label>'
            . '<input class="form-control mb-2" id="' . $prefix . '-search" type="search" autocomplete="off" '
            . 'placeholder="Name oder Benutzername" data-team-user-search>'
            . '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">'
            . '<div class="form-check"><input class="form-check-input" id="' . $prefix . '-selected" type="checkbox" data-team-user-selected-only>'
            . '<label class="form-check-label" for="' . $prefix . '-selected">Nur Zugeordnete</label></div>'
            . '<span class="small text-secondary" data-team-user-count aria-live="polite"></span></div></div>'
            . '<div class="team-user-list" data-team-user-list>';
        foreach ($users as $user) {
            $id = (int) $user['id'];
            $html .= '<label class="team-user-entry" for="' . $prefix . '-' . $id . '" data-team-user-entry data-search-text="'
                . Security::escape((string) $user['name'] . ' ' . (string) $user['username']) . '">'
                . '<input class="form-check-input" type="checkbox" name="user_ids[]" value="'
                . $id . '" id="' . $prefix . '-' . $id . '"' . (in_array($id, $selected, true) ? ' checked' : '')
                . '><span>' . Security::escape((string) $user['name']) . ' ('
                . Security::escape((string) $user['username']) . ')</span></label>';
        }
        return $html . ($users === [] ? '<p class="form-text">Es sind keine Personen vorhanden.</p>' : '')
            . '<p class="form-text" data-team-user-empty hidden>Keine passenden Personen gefunden.</p></div></fieldset>';
    }

    public static function teams(
        array $teams, array $users, array $assignments, string $csrf,
        string $form = '', array $input = [], string $error = '', array $inlineInput = []
    ): string
    {
        $header = '<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">'
            . '<h1 class="h3 mb-0">Mannschaften</h1></div>';
        $createInput = ($input['id'] ?? '') === '' ? $input : [];
        $editInput = ($input['id'] ?? '') !== '' ? $input : [];

        $selected = [];
        $names = [];
        foreach ($assignments as $assignment) {
            $teamId = (int) $assignment['team_id'];
            $selected[$teamId][] = (int) $assignment['id'];
            $names[$teamId][] = (string) $assignment['name'];
        }
        $rows = '';
        $hasChanges = false;
        foreach ($teams as $team) {
            $id = (int) $team['id'];
            $name = Security::escape((string) $team['name']);
            $active = (bool) $team['is_active'];
            $spielplusMatches = (bool) ($team['spielplus_matches'] ?? false);
            $officialReferee = (bool) ($team['official_referee'] ?? false);
            $original = [
                'name' => $team['name'],
                'is_active' => $active ? '1' : '0',
                'spielplus_matches' => $spielplusMatches,
                'official_referee' => $officialReferee,
            ];
            $values = $inlineInput[$id] ?? $original;
            $hasChanges = $hasChanges || $values !== $original;
            $prefix = 'teams[' . $id . ']';
            $personNames = $names[$id] ?? [];
            $displayNames = implode(', ', array_slice($personNames, 0, 3));
            if (count($personNames) > 3) {
                $displayNames .= ' und ' . (count($personNames) - 3) . ' weitere';
            }
            $rows .= '<tr data-resource-row data-resource-id="' . $id . '" data-team-row data-original="'
                . Security::escape(json_encode($original, JSON_THROW_ON_ERROR))
                . '"><td class="resource-name-cell" data-label="Name"><span class="team-inline-name-wrap">'
                . '<button type="button" class="resource-drag-handle" data-resource-drag-handle draggable="true" '
                . 'aria-label="Mannschaft verschieben: ' . $name . '" '
                . 'title="Ziehen oder mit den Pfeiltasten verschieben">↕</button> '
                . '<input class="form-control team-inline-name" name="' . $prefix . '[name]" data-team-field="name" form="teams-table-form'
                . '" value="' . Security::escape((string) $values['name']) . '" maxlength="120" required'
                . ' aria-label="Name: ' . $name . '">'
                . '</span></td>' . self::teamInlineFields($prefix, $values, $name)
                . '<td data-label="Zugeordnete Personen">' . Security::escape($displayNames ?: '—') . '</td>'
                . '<td class="resource-actions-cell" data-label="Aktionen">'
                . '<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-sm btn-outline-secondary" data-team-edit data-team-id="' . $id
                . '" data-team-name="' . $name
                . '" data-team-user-ids="' . Security::escape(json_encode($selected[$id] ?? [], JSON_THROW_ON_ERROR))
                . '" aria-label="Personen zuordnen: ' . $name . '">Personen zuordnen</button>'
                . '<button type="button" class="btn btn-sm btn-outline-danger" data-team-delete data-team-id="' . $id
                . '" data-team-name="' . $name . '">Löschen</button></div></td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="6" class="text-center text-secondary py-4">Es sind noch keine Mannschaften angelegt.</td></tr>';
        }
        $newOriginal = ['name' => '', 'is_active' => '1', 'spielplus_matches' => false, 'official_referee' => false];
        $newRows = '';
        $newIndex = 0;
        foreach ($inlineInput as $key => $values) {
            if (is_string($key) && preg_match('/^new-[0-9]+$/D', $key)) {
                $hasChanges = $hasChanges || $values !== $newOriginal;
                $newRows .= self::teamNewRow((string) $newIndex++, $values, $newOriginal);
            }
        }
        $newRows .= self::teamNewRow((string) $newIndex, $newOriginal, $newOriginal);
        $saveButton = '<button type="submit" class="btn btn-success" form="teams-table-form" data-teams-save'
            . ($hasChanges ? '' : ' disabled') . '>Speichern</button>';
        return $header . '<p id="team-order-status" class="small text-secondary" role="status" aria-live="polite">'
            . 'Ziehe eine Mannschaft am Griff, um die Reihenfolge zu ändern. Mit den Pfeiltasten am Griff kannst du sie ebenfalls verschieben.'
            . '</p><section class="panel-card p-3" data-resource-order-area>'
            . '<form method="post" action="/?action=teams-table-save" id="teams-table-form">'
            . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '"></form>'
            . '<div class="d-flex justify-content-end mb-3">' . $saveButton . '</div><div class="table-responsive">'
            . '<table class="table align-middle mb-0 resource-management-table"><thead><tr><th scope="col">Name</th>'
            . '<th scope="col">Spiele in SpielPlus</th><th scope="col">Schiedsrichter ansetzen</th>'
            . '<th scope="col">Status</th><th scope="col">Zugeordnete Personen</th><th scope="col">Aktionen</th>'
            . '</tr></thead><tbody data-resource-order-group="teams" data-csrf-token="' . Security::escape($csrf)
            . '">' . $rows . '</tbody><tbody data-team-new-rows>' . $newRows . '</tbody></table></div>'
            . '<template id="team-new-row-template"><table><tbody>'
            . self::teamNewRow('__INDEX__', $newOriginal, $newOriginal)
            . '</tbody></table></template>'
            . '<div class="d-flex justify-content-end mt-3">' . $saveButton . '</div></section>'
            . '<dialog id="team-create-dialog" aria-labelledby="team-create-title"' . ($form === 'create' ? ' data-open-on-load' : '') . '>'
            . '<form method="post" action="/?action=team-save"><div class="dialog-header">'
            . '<h2 id="team-create-title" class="h5 mb-0">Mannschaft anlegen</h2>'
            . '<button type="button" class="btn-close" aria-label="Schließen" data-dialog-close></button></div>'
            . '<div class="dialog-body"><input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
            . ($createInput !== [] ? self::inlineError($error) : '')
            . '<label class="form-label" for="team-create-name">Name</label><input class="form-control mb-3" '
            . 'id="team-create-name" name="name" maxlength="120" required value="' . Security::escape((string) ($createInput['name'] ?? '')) . '">'
            . '<div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="team-create-active" name="is_active" value="1"'
            . (($createInput['is_active'] ?? true) ? ' checked' : '') . '><label class="form-check-label" for="team-create-active">Aktiv</label></div>'
            . self::teamMatchSettings('team-create', $createInput)
            . self::teamUserChoices($users, 'team-create-user', $createInput['user_ids'] ?? [])
            . '</div><div class="dialog-footer"><button type="button" class="btn btn-outline-secondary" data-dialog-close>Abbrechen</button>'
            . '<button type="submit" class="btn btn-success" name="continue" value="1">Anlegen &amp; weitere</button>'
            . '<button type="submit" class="btn btn-outline-success">Anlegen und schließen</button></div></form></dialog>'
            . '<dialog id="team-edit-dialog" aria-labelledby="team-edit-title"'
            . ($editInput !== [] ? ' data-restore="' . Security::escape(json_encode($editInput, JSON_THROW_ON_ERROR)) . '"' : '')
            . '><form method="post" action="/?action=team-users-save" id="team-edit-form">'
            . '<div class="dialog-header"><h2 id="team-edit-title" class="h5 mb-0">Personen zuordnen</h2>'
            . '<button type="button" class="btn-close" aria-label="Schließen" data-dialog-close></button></div>'
            . '<div class="dialog-body"><input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '"><input type="hidden" name="id">'
            . ($editInput !== [] ? self::inlineError($error) : '')
            . '<p>Mannschaft: <strong id="team-edit-name"></strong></p>'
            . self::teamUserChoices($users, 'team-edit-user')
            . '</div><div class="dialog-footer"><button type="button" class="btn btn-outline-secondary" data-dialog-close>Abbrechen</button>'
            . '<button type="submit" class="btn btn-success">Speichern</button></div></form></dialog>'
            . '<dialog id="team-delete-dialog" aria-labelledby="team-delete-title"><form method="post" action="/?action=team-delete">'
            . '<div class="dialog-header"><h2 id="team-delete-title" class="h5 mb-0">Mannschaft löschen</h2>'
            . '<button type="button" class="btn-close" aria-label="Schließen" data-dialog-close></button></div>'
            . '<div class="dialog-body"><input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '"><input type="hidden" name="id">'
            . '<p>Möchtest du die Mannschaft <strong id="team-delete-name"></strong> dauerhaft löschen?</p>'
            . '<p class="mb-0">Die Zuordnungen werden entfernt. Bestehende Buchungen bleiben erhalten.</p></div>'
            . '<div class="dialog-footer"><button type="button" class="btn btn-outline-secondary" data-dialog-close>Abbrechen</button>'
            . '<button type="submit" class="btn btn-danger">Löschen</button></div></form></dialog>';
    }

    private static function teamNewRow(string $index, array $values, array $original): string
    {
        $prefix = 'teams[new-' . $index . ']';
        return '<tr data-team-row data-team-new data-team-index="' . $index . '" data-original="'
            . Security::escape(json_encode($original, JSON_THROW_ON_ERROR))
            . '"><td data-label="Name"><input class="form-control team-inline-name" name="' . $prefix . '[name]" data-team-field="name"'
            . ' form="teams-table-form" value="' . Security::escape((string) $values['name']) . '" maxlength="120"'
            . ($values !== $original ? ' required' : '') . ' aria-label="Name der neuen Mannschaft"></td>'
            . self::teamInlineFields($prefix, $values, 'Neue Mannschaft')
            . '<td data-label="Zugeordnete Personen">—</td>'
            . '<td class="resource-actions-cell" data-label="Aktionen">—</td></tr>';
    }

    private static function teamInlineFields(string $prefix, array $values, string $label): string
    {
        return '<td data-label="Spiele in SpielPlus"><input class="form-check-input" type="checkbox"'
            . ' name="' . $prefix . '[spielplus_matches]" data-team-field="spielplus_matches" value="1" form="teams-table-form"'
            . (!empty($values['spielplus_matches']) ? ' checked' : '')
            . ' aria-label="Spiele in SpielPlus: ' . $label . '"></td>'
            . '<td data-label="Schiedsrichter ansetzen"><input class="form-check-input" type="checkbox"'
            . ' name="' . $prefix . '[official_referee]" data-team-field="official_referee" value="1" form="teams-table-form"'
            . (!empty($values['official_referee']) ? ' checked' : '')
            . ' aria-label="Schiedsrichter ansetzen: ' . $label . '"></td>'
            . '<td data-label="Status"><select class="form-select form-select-sm" name="' . $prefix . '[is_active]" data-team-field="is_active" form="teams-table-form'
            . '" aria-label="Status: ' . $label . '"><option value="1"'
            . (($values['is_active'] ?? '') === '1' ? ' selected' : '') . '>Aktiv</option><option value="0"'
            . (($values['is_active'] ?? '') === '0' ? ' selected' : '') . '>Deaktiviert</option></select></td>';
    }

    private static function teamMatchSettings(string $prefix, array $values = []): string
    {
        $html = '';
        foreach ([
            'spielplus_matches' => 'Spiele in SpielPlus anlegen',
            'official_referee' => 'Offiziellen Schiedsrichter ansetzen',
        ] as $key => $label) {
            $id = $prefix . '-' . $key;
            $html .= '<div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="'
                . $id . '" name="' . $key . '" value="1"' . (!empty($values[$key]) ? ' checked' : '')
                . '><label class="form-check-label" for="' . $id . '">' . $label . '</label></div>';
        }
        return $html;
    }

    public static function users(array $users, string $csrf, int $actorId, string $error = '', string $form = '', array $teams = []): string
    {
        $rows = '';
        foreach ($users as $user) {
            $id = (int) $user['id'];
            $roleLabels = ['admin' => 'Admin', 'manager' => 'Verwalter', 'trainer' => 'Trainer'];
            $statusLabels = ['active' => 'Aktiv', 'invited' => 'Eingeladen', 'inactive' => 'Deaktiviert'];
            $fullName = (string) $user['name'];
            $betaBadge = !empty($user['is_beta_user']) ? ' <span class="badge text-bg-secondary">Beta</span>' : '';
            $teamName = (string) ($user['team_name'] ?? '');
            $displayTeam = $teamName !== '' ? $teamName : '—';
            $loginActivityAvailable = (bool) ($user['login_activity_available'] ?? false);
            $lastLoginAt = $user['last_login_at'] ?? null;
            $lastLogin = !$loginActivityAvailable
                ? 'Migration ausstehend'
                : ($lastLoginAt === null
                    ? 'Noch nicht erfasst'
                    : (new \DateTimeImmutable((string) $lastLoginAt, new \DateTimeZone('UTC')))
                        ->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y, H:i'));
            $rows .= '<tr data-user-search-row><td class="user-desktop-cell fw-semibold">' . Security::escape($fullName) . $betaBadge
                . '</td><td class="user-desktop-cell">' . Security::escape($displayTeam)
                . '</td><td class="user-desktop-cell">' . Security::escape((string) ($user['email'] ?? '—'))
                . '</td><td class="user-desktop-cell">' . Security::escape((string) ($user['username'] ?? '—'))
                . '</td><td class="user-desktop-cell">' . Security::escape($roleLabels[$user['role']] ?? $user['role'])
                . '</td><td class="user-desktop-cell">' . Security::escape($statusLabels[$user['status']] ?? $user['status'])
                . '</td><td class="user-desktop-cell">' . Security::escape($lastLogin)
                . '</td><td class="user-mobile-cell user-mobile-name">'
                . '<div data-label="Name">' . Security::escape($fullName) . $betaBadge . '</div>'
                . '<div data-label="Mannschaften">' . Security::escape($displayTeam) . '</div></td>'
                . '<td class="user-mobile-cell user-mobile-account">'
                . '<div data-label="Benutzername">' . Security::escape((string) ($user['username'] ?? '—')) . '</div>'
                . '<div data-label="E-Mail">' . Security::escape((string) ($user['email'] ?? '—')) . '</div></td>'
                . '<td class="user-mobile-cell user-mobile-role-status">'
                . '<div data-label="Rolle">' . Security::escape($roleLabels[$user['role']] ?? $user['role']) . '</div>'
                . '<div data-label="Status">' . Security::escape($statusLabels[$user['status']] ?? $user['status']) . '</div></td>'
                . '<td class="user-mobile-cell user-mobile-login-activity">'
                . '<div data-label="Letzter Login">' . Security::escape($lastLogin) . '</div></td>'
                . '<td class="user-actions-cell"><div class="user-row-actions d-flex flex-wrap gap-2 align-items-start">'
                . '<button class="btn btn-sm btn-outline-secondary text-nowrap" type="button" aria-label="Benutzer ändern" title="Benutzer ändern" data-edit-user'
                . ' data-user-id="' . $id . '" data-user-name="' . Security::escape($fullName)
                . '" data-user-team-ids="' . Security::escape(json_encode($user['team_ids'] ?? [], JSON_THROW_ON_ERROR))
                . '" data-user-email="' . Security::escape((string) ($user['email'] ?? ''))
                . '" data-user-username="' . Security::escape((string) $user['username'])
                . '" data-user-role="' . Security::escape((string) $user['role'])
                . '" data-user-status="' . Security::escape((string) $user['status'])
                . '" data-user-booking-notifications="' . ((bool) ($user['booking_notifications_enabled'] ?? true) ? 'true' : 'false')
                . '" data-user-push-notifications="' . ((bool) ($user['push_notifications_enabled'] ?? true) ? 'true' : 'false')
                . '" data-user-beta="' . (!empty($user['is_beta_user']) ? 'true' : 'false')
                . '" data-user-has-password="' . ((bool) $user['has_password'] ? 'true' : 'false')
                . '" data-user-self="' . ($id === $actorId ? 'true' : 'false')
                . '"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 20l4-.8L19 8.2 15.8 5 4.8 16zM14 6.8l3.2 3.2"/></svg></button>'
                . '<button class="btn btn-sm btn-outline-secondary" type="button" aria-label="Passwort ändern" title="Passwort ändern" data-user-password'
                . ' data-user-id="' . $id . '" data-user-name="' . Security::escape($fullName) . '">'
                . '<svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="8" cy="15" r="4"/><path d="M11 12L20 3m-3 3 2 2m-5 1 2 2"/></svg></button>'
                . ($id === $actorId ? '' : '<button class="btn btn-sm btn-outline-danger text-nowrap" type="button" aria-label="Benutzer löschen" title="Benutzer löschen" data-delete-user'
                    . ' data-user-id="' . $id . '" data-user-name="' . Security::escape($fullName)
                    . '"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 7h16M9 7V4h6v3m3 0-1 13H7L6 7m4 3v7m4-7v7"/></svg></button>')
                . '</div></td></tr>';
        }

        $empty = $rows === '' ? '<tr><td colspan="12" class="text-center text-secondary py-4">'
            . 'Es sind noch keine Benutzer angelegt.</td></tr>' : $rows;

        $header = '<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">'
            . '<h1 class="h3 mb-0">Benutzerverwaltung</h1>'
            . '<details class="user-actions-menu"><summary class="btn btn-success">Hinzufügen</summary>'
            . '<div class="user-actions-menu-items">'
            . '<a href="/?page=users&amp;form=invite" data-user-create="invite">Per E-Mail einladen</a>'
            . '<a href="/?page=users&amp;form=create" data-user-create="create">Ohne E-Mail anlegen</a>'
            . '</div></details></div>'
            . (in_array($form, ['invite', 'create'], true) ? '' : self::inlineError($error));

        return $header . '<section class="panel-card p-3">'
            . '<p class="text-secondary">Erfolgreiche Anmeldungen werden ab Aktivierung der Erfassung protokolliert; frühere Logins sind nicht enthalten. Einzelne Anmeldeereignisse werden nach sieben Tagen automatisch gelöscht.</p>'
            . ($rows === '' ? '' : '<div class="user-search mb-3" data-user-search hidden>'
                . '<label class="form-label" for="user-search">Benutzer suchen</label>'
                . '<input class="form-control" id="user-search" type="search" autocomplete="off"'
                . ' placeholder="Name oder E-Mail" aria-controls="user-management-table">'
                . '<p class="form-text mb-0" role="status" data-user-search-status></p></div>')
            . '<div class="table-responsive">'
            . '<table id="user-management-table" class="table align-middle mb-0 user-management-table">'
            . '<thead><tr><th class="user-desktop-cell">Name</th><th class="user-desktop-cell">Mannschaften</th>'
            . '<th class="user-desktop-cell">E-Mail</th><th class="user-desktop-cell">Benutzername</th>'
            . '<th class="user-desktop-cell">Rolle</th><th class="user-desktop-cell">Status</th>'
            . '<th class="user-desktop-cell">Letzter Login</th>'
            . '<th scope="col" class="user-mobile-cell"><span>Name</span><span>Mannschaften</span></th>'
            . '<th scope="col" class="user-mobile-cell"><span>Benutzername</span><span>E-Mail</span></th>'
            . '<th scope="col" class="user-mobile-cell"><span>Rolle</span><span>Status</span></th>'
            . '<th scope="col" class="user-mobile-cell"><span>Letzter Login</span></th>'
            . '<th class="user-actions-heading">Aktionen</th></tr></thead><tbody>'
            . $empty . '</tbody></table></div></section>'
            . self::userEditDialog($csrf, $teams)
            . self::userCreateDialog($csrf, $teams, true, $form === 'invite', $form === 'invite' ? $error : '')
            . self::userCreateDialog($csrf, $teams, false, $form === 'create', $form === 'create' ? $error : '')
            . self::passwordDialog($csrf, false)
            . '<dialog id="delete-user-dialog" aria-labelledby="delete-user-title">'
            . '<form method="post" action="/?action=user-delete">'
            . '<div class="dialog-header"><h2 id="delete-user-title" class="h5 mb-0">Benutzer löschen</h2>'
            . '<button type="button" class="btn-close" aria-label="Schließen" data-dialog-close></button></div>'
            . '<div class="dialog-body"><input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
            . '<input type="hidden" name="id" id="delete-user-id">'
            . '<p>Benutzer <strong id="delete-user-name"></strong> wirklich endgültig löschen?</p>'
            . '<p class="mb-0 text-secondary">Alle zugehörigen Reservierungen bleiben erhalten und werden keinem Benutzer mehr zugeordnet.</p></div>'
            . '<div class="dialog-footer"><button type="button" class="btn btn-outline-secondary" data-dialog-close>'
            . 'Abbrechen</button><button class="btn btn-danger" type="submit">Löschen</button></div></form></dialog>';
    }

    private static function passwordDialog(string $csrf, bool $own): string
    {
        $prefix = $own ? 'own-password' : 'user-password';
        return '<dialog id="' . $prefix . '-dialog" aria-labelledby="' . $prefix . '-title">'
            . '<form method="post" action="/?action=' . ($own ? 'profile-password' : 'user-password') . '">'
            . '<div class="dialog-header"><h2 id="' . $prefix . '-title" class="h5 mb-0">Passwort ändern</h2>'
            . '<button type="button" class="btn-close" aria-label="Schließen" data-dialog-close></button></div>'
            . '<div class="dialog-body"><input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
            . ($own
                ? '<label class="form-label" for="own-password-current">Aktuelles Passwort</label>'
                    . '<input class="form-control mb-3" id="own-password-current" name="current_password" type="password" autocomplete="current-password" required>'
                : '<input type="hidden" name="id"><p>Neues Passwort für <strong data-password-user-name></strong> festlegen.</p>')
            . '<label class="form-label" for="' . $prefix . '-new">Neues Passwort (mindestens 12 Zeichen)</label>'
            . '<input class="form-control mb-3" id="' . $prefix . '-new" name="password" type="password" minlength="12" maxlength="200" autocomplete="new-password" required>'
            . '<label class="form-label" for="' . $prefix . '-confirm">Passwort wiederholen</label>'
            . '<input class="form-control" id="' . $prefix . '-confirm" name="password_confirm" type="password" minlength="12" maxlength="200" autocomplete="new-password" required></div>'
            . '<div class="dialog-footer"><button type="button" class="btn btn-outline-secondary" data-dialog-close>Abbrechen</button>'
            . '<button class="btn btn-success" type="submit">Speichern</button></div></form></dialog>';
    }

    private static function userEditDialog(string $csrf, array $teams): string
    {
        return '<dialog id="user-edit-dialog" aria-labelledby="user-edit-title">'
            . '<form method="post" action="/?action=user-update" id="user-edit-form">'
            . '<div class="dialog-header"><h2 class="h5 mb-0" id="user-edit-title">Benutzer ändern</h2>'
            . '<button type="button" class="btn-close" aria-label="Schließen" data-dialog-close></button></div>'
            . '<div class="dialog-body"><input type="hidden" name="_csrf" value="' . Security::escape($csrf)
            . '"><input type="hidden" name="id">'
            . self::profileFields([], $teams, [], 'user-edit')
            . '<input type="hidden" name="beta_user_present" value="1">'
            . '<div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="user-edit-beta" name="is_beta_user" value="1">'
            . '<label class="form-check-label" for="user-edit-beta">Beta-Benutzer</label>'
            . '<div class="form-text">Nur Beta-Benutzer können Push-Benachrichtigungen verwenden.</div></div>'
            . '<label class="form-label" for="user-edit-role">Rolle</label>'
            . '<select class="form-select mb-2" id="user-edit-role" name="role">'
            . '<option value="admin">Admin</option><option value="manager">Verwalter</option>'
            . '<option value="trainer">Trainer</option></select>'
            . '<input type="hidden" name="role" id="user-edit-locked-role" disabled>'
            . '<div id="user-edit-self-role-hint" class="form-text" hidden>Du kannst deine eigene Administratorrolle nicht ändern.</div>'
            . '<label class="form-label" for="user-edit-status">Status</label>'
            . '<select class="form-select" id="user-edit-status" name="status">'
            . '<option value="active">Aktiv</option><option value="invited">Eingeladen</option>'
            . '<option value="inactive">Deaktiviert</option></select>'
            . '<input type="hidden" name="status" id="user-edit-locked-status" disabled>'
            . '<div id="user-edit-self-status-hint" class="form-text" hidden>Du kannst dein eigenes Benutzerkonto nicht deaktivieren.</div>'
            . '<div id="user-edit-password-status-hint" class="form-text" hidden>Für die Aktivierung muss zuerst ein Passwort festgelegt werden.</div></div>'
            . '<div class="dialog-footer"><button type="button" class="btn btn-outline-secondary" data-dialog-close>'
            . 'Abbrechen</button><button type="submit" class="btn btn-success">Speichern</button></div>'
            . '</form></dialog>';
    }

    public static function profile(array $user, string $csrf): string
    {
        return '<dialog id="own-profile-dialog" aria-labelledby="own-profile-title">'
            . '<form method="post" action="/?action=profile-update">'
            . '<div class="dialog-header"><h2 id="own-profile-title" class="h5 mb-0">Meine Daten</h2>'
            . '<button type="button" class="btn-close" aria-label="Schließen" data-dialog-close></button></div>'
            . '<div class="dialog-body">'
            . '<p class="text-secondary">Hier kannst du deinen Namen, deine Mannschaft und deine E-Mail-Adresse ändern.</p>'
            . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
            . self::profileFields($user, $user['teams'] ?? [], array_column($user['assigned_teams'] ?? [], 'id'), 'profile')
            . '</div><div class="dialog-footer">'
            . '<button type="button" class="btn btn-outline-secondary" data-dialog-close>Abbrechen</button>'
            . '<button class="btn btn-success" type="submit">Speichern</button>'
            . '</div></form></dialog>';
    }

    private static function pushSettings(array $user, string $csrf): string
    {
        return '<dialog id="own-push-dialog" aria-labelledby="own-push-title">'
            . '<form method="post" action="/?action=push-settings-update">'
            . '<div class="dialog-header"><h2 id="own-push-title" class="h5 mb-0">Push-Benachrichtigungen <span class="badge text-bg-secondary">Beta</span></h2>'
            . '<button type="button" class="btn-close" aria-label="Schließen" data-dialog-close></button></div>'
            . '<div class="dialog-body"><input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
            . self::pushPreferenceField($user, 'profile')
            . '<div class="mb-3" data-push-controls>'
            . '<button class="btn btn-outline-secondary" type="button" data-push-toggle disabled>Wird geprüft …</button>'
            . '<p class="form-text mb-0" data-push-status role="status" aria-live="polite"></p></div>'
            . '<section aria-labelledby="push-devices-title" data-push-devices>'
            . '<h3 id="push-devices-title" class="h6">Geräte</h3>'
            . '<p class="form-text mt-0 mb-0" data-push-devices-status role="status" aria-live="polite">Lädt …</p>'
            . '<ul class="list-group" data-push-devices-list></ul></section>'
            . '</div><div class="dialog-footer">'
            . '<button type="button" class="btn btn-outline-secondary" data-dialog-close>Abbrechen</button>'
            . '<button class="btn btn-success" type="submit">Speichern</button>'
            . '</div></form></dialog>';
    }

    private static function profileFields(
        array $user, array $teams, array $selectedTeams, string $prefix,
        bool $creating = false, bool $includeEmail = true
    ): string
    {
        return '<div class="mb-3"><label class="form-label" for="' . $prefix . '-username">Benutzername</label>'
            . '<input class="form-control" id="' . $prefix . '-username"'
            . ($creating
                ? ' name="username" minlength="3" maxlength="80" pattern="[a-zA-Z0-9][a-zA-Z0-9._-]{2,79}" autocomplete="username" required'
                : ' readonly tabindex="-1"')
            . ' value="' . Security::escape((string) ($user['username'] ?? '')) . '">'
            . '<div class="form-text">' . ($creating
                ? '3–80 Zeichen: Buchstaben, Zahlen, Punkt, Bindestrich oder Unterstrich.'
                : 'Der Benutzername kann nicht geändert werden.') . '</div></div>'
            . '<div class="mb-3"><label class="form-label" for="' . $prefix . '-name">Name</label>'
            . '<input class="form-control" id="' . $prefix . '-name" name="name" maxlength="241" required value="'
            . Security::escape((string) ($user['name'] ?? '')) . '"></div>'
            . (!$includeEmail ? '' : '<div class="mb-3"><label class="form-label" for="' . $prefix . '-email">E-Mail</label>'
            . '<input class="form-control" id="' . $prefix . '-email" name="email" type="email" maxlength="254" value="'
            . Security::escape((string) ($user['email'] ?? '')) . '"' . ($creating ? ' required' : '') . '></div>')
            . (!$includeEmail ? '' : '<input type="hidden" name="booking_notifications_present" value="1">'
            . '<div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="' . $prefix . '-booking-notifications" name="booking_notifications_enabled" value="1"'
            . ((bool) ($user['booking_notifications_enabled'] ?? true) ? ' checked' : '') . '>'
            . '<label class="form-check-label" for="' . $prefix . '-booking-notifications">E-Mail-Benachrichtigungen zu Buchungen erhalten</label>'
            . '<div class="form-text">Beim Abschalten werden vorgemerkte Buchungsmails verworfen. Einladungen und Passwort-Reset bleiben möglich.</div></div>')
            . ($creating || $prefix === 'profile' ? '' : self::pushPreferenceField($user, $prefix))
            . '<div data-profile-team-picker>'
            . self::teamChoices($teams, $selectedTeams, $prefix . '-team')
            . '<fieldset class="mb-3" data-profile-team-controls hidden><legend class="form-label fs-6">Mannschaften (optional)</legend>'
            . '<div class="pitch-rows" data-profile-team-rows></div>'
            . '<button class="btn btn-outline-secondary" type="button" data-profile-team-add>Mannschaft hinzufügen</button>'
            . '<p class="form-text" data-profile-team-empty hidden>Es sind keine Mannschaften vorhanden.</p>'
            . '<p class="text-danger mt-2 mb-0" role="status" aria-live="polite" data-profile-team-error hidden></p>'
            . '</fieldset></div>';
    }

    private static function pushPreferenceField(array $user, string $prefix): string
    {
        return '<input type="hidden" name="push_notifications_present" value="1">'
            . '<div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="' . $prefix . '-push-notifications" name="push_notifications_enabled" value="1"'
            . ((bool) ($user['push_notifications_enabled'] ?? true) ? ' checked' : '') . '>'
            . '<label class="form-check-label" for="' . $prefix . '-push-notifications">Push-Benachrichtigungen erlauben</label>'
            . '<div class="form-text">Die Freigabe auf jedem Gerät ist zusätzlich erforderlich.</div></div>';
    }

    private static function userCreateDialog(string $csrf, array $teams, bool $invite, bool $open, string $error): string
    {
        $prefix = $invite ? 'invite-user' : 'create-user';
        $title = $invite ? 'Benutzer per E-Mail einladen' : 'Benutzer ohne E-Mail-Adresse anlegen';
        return '<dialog id="' . $prefix . '-dialog" aria-labelledby="' . $prefix . '-title"'
            . ($open ? ' open data-open-on-load' : '') . '>'
            . '<form method="post" action="/?action=user-' . ($invite ? 'invite' : 'create') . '">'
            . '<div class="dialog-header"><h2 class="h5 mb-0" id="' . $prefix . '-title">' . $title . '</h2>'
            . '<a class="btn-close" aria-label="Schließen" href="/?page=users" data-dialog-close></a></div>'
            . '<div class="dialog-body">' . self::inlineError($error)
            . '<p class="text-secondary">' . ($invite
                ? 'Die eingeladene Person legt ihr Passwort über den Einladungslink selbst fest.'
                : 'Die Anmeldung erfolgt mit Benutzername und Startpasswort.') . '</p>'
            . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
            . self::profileFields([], $teams, [], $prefix, true, $invite)
            . '<div class="mb-3"><label class="form-label" for="' . $prefix . '-role">Rolle</label>'
            . '<select class="form-select" id="' . $prefix . '-role" name="role">'
            . '<option value="trainer">Trainer</option><option value="manager">Verwalter</option>'
            . '<option value="admin">Admin</option></select></div>'
            . '<div class="mb-3"><label class="form-label" for="' . $prefix . '-status">Status</label>'
            . '<input class="form-control" id="' . $prefix . '-status" readonly value="' . ($invite ? 'Eingeladen' : 'Aktiv') . '"></div>'
            . ($invite ? '' : '<div class="mb-3"><label class="form-label" for="create-user-password">Startpasswort (mindestens 12 Zeichen)</label>'
            . '<input class="form-control" id="create-user-password" type="password" name="password" minlength="12" '
            . 'maxlength="200" autocomplete="new-password" required></div>'
            . '<div class="mb-3"><label class="form-label" for="create-user-password-confirm">Passwort wiederholen</label>'
            . '<input class="form-control" id="create-user-password-confirm" type="password" name="password_confirm" '
            . 'minlength="12" maxlength="200" autocomplete="new-password" required></div>')
            . '</div><div class="dialog-footer"><a class="btn btn-outline-secondary" href="/?page=users" data-dialog-close>Abbrechen</a>'
            . '<button class="btn btn-success" type="submit">' . ($invite ? 'Einladen' : 'Anlegen') . '</button>'
            . '</div></form></dialog>';
    }

    public static function resources(
        array $resources,
        array $categories,
        string $csrf,
        string $error = '',
        string $form = '',
        string $selectedCategory = ''
    ): string
    {
        $categoryUrl = $selectedCategory === '' ? '' : '&amp;category=' . rawurlencode($selectedCategory);
        $categoryField = '<input type="hidden" name="return_category" value="' . Security::escape($selectedCategory) . '">';
        $createLabel = match ($selectedCategory) {
            'pitch' => 'Platz anlegen',
            'bus' => 'Fahrzeug anlegen',
            'cabin' => 'Kabine anlegen',
            default => 'Ressource anlegen',
        };
        $categoryOptions = '';
        foreach ($categories as $category) {
            $code = (string) $category['code'];
            if ($selectedCategory !== '' && $selectedCategory !== $code) {
                continue;
            }
            $name = (string) $category['name'];
            $categoryOptions .= '<option value="' . Security::escape($code) . '">' . Security::escape($name) . '</option>';
        }

        $resourceSections = '';
        foreach ($categories as $category) {
            $code = (string) $category['code'];
            if ($selectedCategory !== '' && $selectedCategory !== $code) {
                continue;
            }
            $label = match ($code) {
                'pitch' => 'Plätze',
                'bus' => 'Fahrzeuge',
                'cabin' => 'Kabinen',
                default => (string) $category['name'],
            };
            $resourceRows = '';
            foreach ($resources as $resource) {
                if ($resource['type'] !== $code) {
                    continue;
                }

                $active = (bool) $resource['is_active'];
                $resourceRows .= '<tr data-resource-row data-resource-id="' . (int) $resource['id']
                    . '" data-resource-category="' . Security::escape($code) . '">'
                    . '<td class="resource-name-cell" data-label="Name"><span><button type="button" class="resource-drag-handle" data-resource-drag-handle draggable="true" '
                    . 'aria-label="Ressource verschieben: ' . Security::escape($resource['name']) . '" '
                    . 'title="Ziehen oder mit den Pfeiltasten verschieben">↕</button> '
                    . Security::escape($resource['name'])
                    . ($code === 'cabin' && (bool) ($resource['is_standard_cabin'] ?? true) ? ' <span class="badge text-bg-secondary">Standard</span>' : '')
                    . '</span></td><td data-label="Status">'
                    . ($active ? 'Aktiv' : 'Deaktiviert') . '</td><td class="resource-actions-cell" data-label="Aktionen"><div class="d-flex flex-wrap gap-2">'
                    . '<form method="post" action="/?action=resource-active"><input type="hidden" name="_csrf" value="'
                    . Security::escape($csrf) . '">' . $categoryField . '<input type="hidden" name="id" value="' . (int) $resource['id']
                    . '"><input type="hidden" name="active" value="' . ($active ? '0' : '1')
                    . '"><button class="btn btn-sm ' . ($active ? 'btn-outline-danger' : 'btn-success') . '" type="submit">'
                    . ($active ? 'Deaktivieren' : 'Aktivieren') . '</button></form>'
                    . '<button type="button" class="btn btn-sm btn-outline-secondary" data-resource-edit'
                    . ' data-resource-id="' . (int) $resource['id'] . '" data-resource-name="'
                    . Security::escape($resource['name']) . '" data-resource-type="' . Security::escape($code)
                    . '" data-standard-cabin="' . ((bool) ($resource['is_standard_cabin'] ?? true) ? '1' : '0') . '">Bearbeiten</button>'
                    . '<button type="button" class="btn btn-sm btn-outline-danger" data-resource-delete'
                    . ' data-resource-id="' . (int) $resource['id'] . '" data-resource-name="'
                    . Security::escape($resource['name']) . '">Löschen</button></div></td></tr>';
            }
            if ($resourceRows === '') {
                $resourceRows = '<tr><td colspan="3" class="text-center text-secondary py-4">'
                    . 'In dieser Kategorie sind noch keine Ressourcen angelegt.</td></tr>';
            }
            $resourceSections .= '<section class="panel-card p-3 mb-3" data-resource-order-area><h2 class="h5">'
                . Security::escape($label) . '</h2><div class="table-responsive">'
                . '<table class="table align-middle mb-0 resource-management-table"><thead><tr><th scope="col">Name</th>'
                . '<th scope="col">Status</th><th scope="col">Aktionen</th></tr></thead>'
                . '<tbody data-resource-order-group="' . Security::escape($code)
                . '" data-csrf-token="' . Security::escape($csrf) . '">' . $resourceRows
                . '</tbody></table></div></section>';
        }

        $header = '<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">'
            . '<h1 class="h3 mb-0">' . Security::escape(match ($selectedCategory) {
                'pitch' => 'Plätze', 'bus' => 'Fahrzeuge', 'cabin' => 'Kabinen', default => 'Ressourcen',
            }) . '</h1>'
            . '<a class="btn btn-success" href="/?page=resources' . $categoryUrl . '&amp;form=create" '
            . 'aria-label="' . Security::escape($createLabel) . '" title="' . Security::escape($createLabel)
            . '"><span aria-hidden="true">+</span></a>'
            . '</div>' . self::inlineError($error);

        if ($form === 'create') {
            return $header . '<section class="panel-card p-3"><div class="d-flex justify-content-between '
                . 'align-items-center gap-3 mb-3"><h2 class="h5 mb-0">' . Security::escape($createLabel) . '</h2>'
                . '<a class="btn btn-outline-secondary btn-sm" href="/?page=resources' . $categoryUrl . '">Zurück</a></div>'
                . '<form method="post" action="/?action=resource-save"><input type="hidden" name="_csrf" value="'
                . Security::escape($csrf) . '">' . $categoryField
                . ($selectedCategory !== ''
                    ? '<input type="hidden" name="type" value="' . Security::escape($selectedCategory) . '">'
                    : '<div class="mb-3"><label class="form-label">Kategorie</label>'
                        . '<select class="form-select" name="type" data-resource-create-type>' . $categoryOptions . '</select></div>')
                . '<div class="mb-3"><label class="form-label">Name</label><input class="form-control" '
                . 'name="name" maxlength="120" required></div>'
                . '<div class="form-check mb-3" data-resource-create-standard' . ($selectedCategory === 'cabin' ? '' : ' hidden') . '>'
                . '<input type="hidden" name="is_standard_cabin" value="0">'
                . '<input class="form-check-input" type="checkbox" name="is_standard_cabin" value="1" id="resource-create-standard" checked>'
                . '<label class="form-check-label" for="resource-create-standard">Standardkabine</label></div>'
                . '<button class="btn btn-success" type="submit">'
                . 'Anlegen</button></form><p class="small text-secondary mt-3 mb-0">Ressourcen können deaktiviert '
                . 'oder gelöscht werden. Beim Löschen werden auch die verknüpften Buchungen entfernt.</p></section>';
        }

        return $header . '<p id="resource-order-status" class="small text-secondary" role="status" aria-live="polite">'
            . 'Ziehe eine Ressource am Griff, um die Reihenfolge innerhalb ihrer Kategorie zu ändern. '
            . 'Die Reihenfolge gilt auch im Kalender; freie Platz- und Kabinennamen folgen alphabetisch.</p>' . $resourceSections
            . self::resourceEditDialog($csrf, $categoryField) . self::resourceDeleteDialog($csrf, $categoryField);
    }

    private static function resourceEditDialog(string $csrf, string $categoryField): string
    {
        return '<dialog id="resource-edit-dialog" aria-labelledby="resource-edit-title"><form method="post" '
            . 'action="/?action=resource-save" id="resource-edit-form"><div class="dialog-header">'
            . '<h2 id="resource-edit-title" class="h5 mb-0">Ressource bearbeiten</h2>'
            . '<button type="button" class="btn-close" aria-label="Schließen" data-dialog-close></button></div>'
            . '<div class="dialog-body"><input type="hidden" name="_csrf" value="'
            . Security::escape($csrf) . '">' . $categoryField . '<input type="hidden" name="id">'
            . '<label class="form-label" for="resource-edit-name">Name</label><input class="form-control" '
            . 'id="resource-edit-name" name="name" maxlength="120" required>'
            . '<div class="form-check mt-3" data-resource-edit-standard hidden>'
            . '<input type="hidden" name="is_standard_cabin" value="0">'
            . '<input class="form-check-input" type="checkbox" name="is_standard_cabin" value="1" id="resource-edit-standard">'
            . '<label class="form-check-label" for="resource-edit-standard">Standardkabine</label></div>'
            . '</div><div class="dialog-footer">'
            . '<button type="button" class="btn btn-outline-secondary" data-dialog-close>Abbrechen</button>'
            . '<button type="submit" class="btn btn-success">Speichern</button></div></form></dialog>';
    }

    private static function resourceDeleteDialog(string $csrf, string $categoryField): string
    {
        return '<dialog id="resource-delete-dialog" aria-labelledby="resource-delete-title">'
            . '<form method="post" action="/?action=resource-delete"><div class="dialog-header">'
            . '<h2 id="resource-delete-title" class="h5 mb-0">Ressource löschen</h2>'
            . '<button type="button" class="btn-close" aria-label="Schließen" data-dialog-close></button></div>'
            . '<div class="dialog-body"><input type="hidden" name="_csrf" value="'
            . Security::escape($csrf) . '">' . $categoryField . '<input type="hidden" name="id">'
            . '<p>Möchten Sie die Ressource <strong id="resource-delete-name"></strong> dauerhaft löschen?</p>'
            . '<p class="mb-0">Alle Buchungen, die diese Ressource verwenden, werden vollständig einschließlich '
            . 'ihrer weiteren Ressourcenzuordnungen gelöscht. Es werden keine E-Mails versendet. Dieser Vorgang '
            . 'kann nicht rückgängig gemacht werden.</p></div><div class="dialog-footer">'
            . '<button type="button" class="btn btn-outline-secondary" data-dialog-close>Abbrechen</button>'
            . '<button type="submit" class="btn btn-danger">Löschen</button>'
            . '</div></form></dialog>';
    }

    public static function setupProgress(int $step): string
    {
        [$label, $width] = match ($step) {
            1 => ['Datenbankverbindung', '33.33%'],
            2 => ['Mail-Konfiguration', '66.67%'],
            3 => ['Erstes Administratorkonto', '100%'],
        };
        return '<div class="progress mb-4" role="progressbar" aria-label="Einrichtungsschritt" aria-valuenow="'
            . $step . '" aria-valuemin="1" aria-valuemax="3"><div class="progress-bar" style="width:' . $width . '">'
            . 'Schritt ' . $step . ' von 3: ' . $label . '</div></div>';
    }

    public static function databaseMigrations(array $status, string $csrf): string
    {
        $pending = is_array($status['pending'] ?? null) ? $status['pending'] : [];
        $pendingList = $pending === []
            ? '<p class="mb-0">Es sind keine ausstehenden Migrationen vorhanden.</p>'
            : '<ul class="mb-3">' . implode('', array_map(
                static fn(string $migration): string => '<li><code>' . Security::escape($migration) . '</code></li>',
                $pending
            )) . '</ul>';

        return '<section class="panel-card p-4">'
            . '<h2 class="h4">Datenbankupdates</h2>'
            . '<p>Bereits ausgeführt: ' . (int) ($status['applied_count'] ?? 0)
            . ' · Ausstehend: ' . count($pending) . '</p>'
            . $pendingList
            . '<p class="text-muted">Erstelle vor Schemaänderungen eine Datenbanksicherung. Die Migrationen verändern das Schema; einzelne Schritte können nicht automatisch zurückgerollt werden.</p>'
            . '<form method="post" action="/?action=database-migrate">'
            . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
            . '<button class="btn btn-success" type="submit">Migrationen ausführen</button>'
            . '</form></section>';
    }

    public static function settingsLayout(string $active, string $content): string
    {
        $links = [
            'booking' => ['Buchungen', '/?page=functional-settings&group=booking'],
            'spielplus' => ['SpielPlus', '/?page=functional-settings&group=spielplus'],
            'notifications' => ['Benachrichtigungen', '/?page=functional-settings&group=notifications'],
            'calendar' => ['Kalender', '/?page=functional-settings&group=calendar'],
            'system' => ['Systemeinstellungen', '/?page=system-settings'],
        ];
        $html = '<div class="settings-layout"><nav class="settings-layout-nav panel-card" aria-label="Einstellungsbereiche">';
        foreach ($links as $key => [$label, $url]) {
            $html .= '<a href="' . Security::escape($url) . '"'
                . ($key === $active ? ' aria-current="page"' : '') . '>' . Security::escape($label) . '</a>';
        }
        return $html . '</nav><div class="settings-layout-content">' . $content . '</div></div>';
    }

    public static function functionalSettings(
        string $group, array $values, string $csrf, array $customTypes = [], array $durations = []
    ): string
    {
        $groups = [
            'booking' => [
                'Buchungen',
                'duration_default' => ['Standarddauer (Minuten)', 1, 10080],
                'duration_match' => ['Dauer der Spiel-Platzbelegung (Minuten)', 1, 10080],
                'duration_turnier' => ['Turnierdauer (Minuten)', 1, 10080],
                'duration_bus' => ['Fahrtdauer (Minuten)', 1, 10080],
                'game_offset' => ['Spielbeginn nach Belegungsbeginn (Minuten)', 0, 1439],
            ],
            'spielplus' => [
                'SpielPlus',
                'spielplus_contact_name' => ['Name', 'text'],
                'spielplus_contact_email' => ['E-Mail-Adresse', 'email'],
                'import_young' => ['SpielPlus: Spieldauer E–G-Junioren (Minuten)', 1, 720],
                'import_other' => ['SpielPlus: Spieldauer A–D-Junioren und Erwachsene (Minuten)', 1, 720],
                'import_warmup' => ['SpielPlus: Vorlaufzeit (Minuten)', 0, 720],
            ],
            'notifications' => [
                'Benachrichtigungen',
                'digest_time' => ['Sammelmail ab (Uhrzeiten)', 'times'],
                'urgency_hours' => ['Dringlichkeitsfrist (Stunden)', 1, 720],
                'retention_days' => ['Aufbewahrung versandter Buchungsmails (Tage)', 1, 3650],
            ],
            'calendar' => [
                'Kalender',
                'view' => ['Standardansicht', 'view'],
                'start_hour' => ['Beginn des Standardzeitraums (Stunde)', 0, 23],
                'end_hour' => ['Ende des Standardzeitraums (Stunde)', 1, 24],
            ],
        ];
        $fields = $groups[$group];
        $title = array_shift($fields);
        $html = '<section class="panel-card p-4"><h1 class="h3">' . Security::escape($title)
            . '</h1><form method="post" action="/?action=functional-settings-save">'
            . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
            . '<input type="hidden" name="group" value="' . Security::escape($group) . '">';
        if ($group === 'notifications') {
            $html .= '<p>Die Uhrzeiten gelten für neu vorgemerkte Sammelmails. Die Dringlichkeitsfrist gilt auch für bereits vorgemerkte Nachrichten. Versandte Buchungsmails werden nach Ablauf der Aufbewahrungsfrist vom Scheduler gelöscht.</p>';
        } elseif ($group === 'calendar') {
            $html .= '<p>Termine außerhalb des Standardzeitraums bleiben sichtbar.</p>';
        } elseif ($group === 'booking') {
            $html .= '<p>Die Vorgaben gelten für Buchungen und Buchungsanfragen.</p>';
        } else {
            $html .= '<p>Gespeicherte SpielPlus-Mannschaftsvorgaben bleiben erhalten.</p>';
        }
        $fieldGroups = match ($group) {
            'booking' => ['Buchungsdauern' => $fields],
            'spielplus' => [
                'SpielPlus-verantwortliche Person' => array_slice($fields, 0, 2, true),
                'SpielPlus' => array_slice($fields, 2, 3, true),
            ],
            default => ['' => $fields],
        };
        foreach ($fieldGroups as $groupTitle => $groupFields) {
            if ($groupTitle !== '') {
                $html .= '<fieldset class="mb-4"><legend class="h5">' . Security::escape($groupTitle)
                    . '</legend><div class="row g-3">';
            }
            foreach ($groupFields as $key => $field) {
                [$label, $min] = $field;
                $max = $field[2] ?? null;
                $value = (string) $values[$key];
                $html .= '<div class="' . ($groupTitle !== '' ? 'col-12' : 'mb-3')
                    . '"><label class="form-label" for="setting-' . $key . '">'
                    . Security::escape($label) . '</label>';
                if ($key === 'view') {
                    $options = ['day' => 'Tag', 'week' => 'Woche'];
                    $html .= '<select class="form-select" id="setting-' . $key . '" name="' . $key . '">';
                    foreach ($options as $option => $text) {
                        $html .= '<option value="' . $option . '"' . ((string) $option === $value ? ' selected' : '')
                            . '>' . Security::escape($text) . '</option>';
                    }
                    $html .= '</select>';
                } elseif ($key === 'digest_time') {
                    $html .= '<input class="form-control" id="setting-digest_time" name="digest_time" type="text"'
                        . ' value="' . Security::escape($value) . '" required aria-describedby="digest-time-help">'
                        . '<div id="digest-time-help" class="form-text">Uhrzeiten im Format HH:MM, durch Kommas getrennt, z. B. 09:00, 16:00.</div>';
                } elseif (in_array($key, ['spielplus_contact_name', 'spielplus_contact_email'], true)) {
                    $html .= '<input class="form-control" id="setting-' . $key . '" name="' . $key . '" type="'
                        . $min . '" maxlength="' . ($key === 'spielplus_contact_name' ? '241' : '254')
                        . '" value="' . Security::escape($value) . '" aria-describedby="spielplus-contact-help">';
                    if ($key === 'spielplus_contact_email') {
                        $html .= '<div id="spielplus-contact-help" class="form-text">'
                            . 'Name und E-Mail-Adresse gemeinsam angeben oder beide Felder leer lassen.</div>';
                    }
                } else {
                    $type = 'number';
                    $limits = ' min="' . $min . '" max="' . $max . '" step="1"';
                    $html .= '<input class="form-control" id="setting-' . $key . '" name="' . $key . '" type="'
                        . $type . '"' . $limits . ' value="' . Security::escape($value) . '" required>';
                }
                $html .= '</div>';
            }
            if ($groupTitle === 'Buchungsdauern') {
                foreach ($customTypes as $code => $name) {
                    $html .= '<div class="col-12"><label class="form-label" for="setting-duration-'
                        . Security::escape((string) $code) . '">Dauer für ' . Security::escape($name)
                        . ' (Minuten)</label><input class="form-control" id="setting-duration-'
                        . Security::escape((string) $code)
                        . '" type="number" min="1" max="10080" step="1" name="durations['
                        . Security::escape((string) $code) . ']" value="'
                        . Security::escape((string) ($durations[$code] ?? '')) . '" placeholder="Standarddauer"></div>';
                }
            }
            if ($groupTitle !== '') {
                $html .= '</div></fieldset>';
            }
        }
        $html .= '<button class="btn btn-primary" type="submit">Speichern</button></form>';
        if ($group === 'spielplus') {
            $html .= '<hr class="my-4"><h2 class="h5">SpielPlus-Importeinstellungen löschen</h2>'
                . '<p>Entfernt die Mannschafts- und Platzzuordnungen sowie die gespeicherten Zeiten aller SpielPlus-Mannschaften. '
                . 'Buchungen und allgemeine Vorgaben bleiben erhalten.</p>'
                . '<form method="post" action="/?action=spielplus-mappings-clear" data-confirm-action="spielplus-reset">'
                . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
                . '<button class="btn btn-outline-danger" type="submit">Importeinstellungen löschen</button></form>';
        }
        return $html . '</section>';
    }

    public static function systemSettings(Config $config, array $migrationStatus, string $csrf, array $input = []): string
    {
        if (!array_key_exists('MAIL_TRANSPORT', $input)
            && $config->has('MAIL_TRANSPORT') && $config->get('MAIL_TRANSPORT') === 'smtp'
            && $config->has('MAIL_USERNAME') && $config->get('MAIL_USERNAME') !== '') {
            $input['MAIL_TRANSPORT'] = 'smtp-auth';
        }
        $value = static function (string $key) use ($config, $input): string {
            if (isset($input[$key]) && is_string($input[$key])) {
                return $input[$key];
            }
            return $config->has($key) ? $config->get($key) : '';
        };
        $field = static function (string $key, string $label, string $type = 'text', bool $required = true) use ($value): string {
            $password = $type === 'password';
            return '<div class="mb-3"><label class="form-label" for="setting-' . $key . '">' . $label . '</label>'
                . '<input class="form-control" id="setting-' . $key . '" name="' . $key . '" type="' . $type . '"'
                . ($password ? ' autocomplete="new-password"' : ' value="' . Security::escape($value($key)) . '"')
                . ($required ? ' required' : '') . '>'
                . ($password ? '<div class="form-text">Leer lassen, um das bisherige Passwort beizubehalten. Bei geändertem Benutzernamen neu eingeben.</div>' : '')
                . '</div>';
        };
        $select = static function (string $key, string $label, array $options, string $fallback = '') use ($value): string {
            $selected = $value($key) !== '' ? $value($key) : $fallback;
            $html = '<div class="mb-3"><label class="form-label" for="setting-' . $key . '">' . $label
                . '</label><select class="form-select" id="setting-' . $key . '" name="' . $key . '">';
            foreach ($options as $option => $text) {
                $html .= '<option value="' . Security::escape($option) . '"'
                    . ($selected === $option ? ' selected' : '') . '>' . Security::escape($text) . '</option>';
            }
            return $html . '</select></div>';
        };
        $databaseDialog = '<dialog id="system-database-dialog" aria-labelledby="system-database-title">'
            . '<form method="post" action="/?api=system-settings-database-save" data-system-settings-form data-test-url="/?api=system-settings-database-test">'
            . '<div class="dialog-header"><h2 class="h5 mb-0" id="system-database-title">Datenbankverbindung</h2></div>'
            . '<div class="dialog-body"><input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
            . $field('DB_HOST', 'Datenbank-Host')
            . $field('DB_PORT', 'Datenbank-Port', 'number')
            . $field('DB_NAME', 'Datenbankname')
            . $field('DB_USER', 'Datenbankbenutzer')
            . $field('DB_PASSWORD', 'Datenbankpasswort', 'password', false)
            . '<p>Die Verbindung wird beim Speichern erneut geprüft.</p>'
            . '<div data-system-settings-result role="status" aria-live="polite" hidden></div></div>'
            . '<div class="dialog-footer"><button class="btn btn-outline-secondary" type="button" data-system-settings-close>Abbrechen</button>'
            . '<button class="btn btn-outline-primary" type="button" data-system-settings-test>Verbindung testen</button>'
            . '<button class="btn btn-success" type="submit">Speichern</button></div></form></dialog>';
        $mailDialog = '<dialog id="system-mail-dialog" aria-labelledby="system-mail-title">'
            . '<form method="post" action="/?api=system-settings-mail-save" data-system-settings-form data-test-url="/?api=system-settings-mail-test">'
            . '<div class="dialog-header"><h2 class="h5 mb-0" id="system-mail-title">E-Mail-Einstellungen</h2></div>'
            . '<div class="dialog-body"><input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
            . $select('MAIL_TRANSPORT', 'Versandart', ['mail' => 'PHP mail()', 'smtp' => 'SMTP ohne Authentifizierung', 'smtp-auth' => 'SMTP mit Authentifizierung'], 'mail')
            . $field('MAIL_HOST', 'SMTP-Host', 'text', false)
            . $field('MAIL_PORT', 'SMTP-Port', 'number', false)
            . $select('MAIL_ENCRYPTION', 'SMTP-Verschlüsselung', ['' => 'Nicht gesetzt', 'none' => 'Keine', 'tls' => 'STARTTLS', 'ssl' => 'SSL/TLS'])
            . $field('MAIL_USERNAME', 'SMTP-Benutzername', 'text', false)
            . $field('MAIL_PASSWORD', 'SMTP-Passwort', 'password', false)
            . $field('MAIL_FROM', 'Absender-E-Mail', 'email')
            . $field('MAIL_FROM_NAME', 'Absendername')
            . $field('MAIL_REPLY_TO', 'Reply-To-E-Mail-Adresse', 'email', false)
            . '<div class="mb-3"><label class="form-label" for="setting-mail-test-recipient">Empfänger der Test-E-Mail</label>'
            . '<input class="form-control" id="setting-mail-test-recipient" name="MAIL_TEST_RECIPIENT" type="text" inputmode="email" autocomplete="email">'
            . '<div class="form-text">Nur für den Test; wird nicht gespeichert.</div></div>'
            . '<div data-system-settings-result role="status" aria-live="polite" hidden></div></div>'
            . '<div class="dialog-footer"><button class="btn btn-outline-secondary" type="button" data-system-settings-close>Abbrechen</button>'
            . '<button class="btn btn-outline-primary" type="button" data-system-settings-test>Test-E-Mail senden</button>'
            . '<button class="btn btn-success" type="submit">Speichern</button></div></form></dialog>';

        return '<section class="panel-card p-4 mb-4"><h1 class="h3">Systemeinstellungen</h1>'
            . '<form method="post" action="/?action=system-settings-save">'
            . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">'
            . '<h2 class="h4">Anwendung</h2>'
            . $select('APP_ENV', 'Anwendungsumgebung', ['debug' => 'debug', 'production' => 'production'])
            . $field('APP_URL', 'Anwendungs-URL', 'url')
            . '<button class="btn btn-success" type="submit">Anwendungseinstellungen speichern</button>'
            . '</form></section>'
            . '<section class="panel-card p-4 mb-4"><h2 class="h4">Verbindungen</h2>'
            . '<div class="d-flex flex-column align-items-start gap-2"><button class="btn btn-outline-primary" type="button" data-system-settings-open="system-database-dialog">Datenbankverbindung bearbeiten</button>'
            . '<button class="btn btn-outline-primary" type="button" data-system-settings-open="system-mail-dialog">E-Mail-Einstellungen bearbeiten</button></div></section>'
            . self::databaseMigrations($migrationStatus, $csrf)
            . $databaseDialog . $mailDialog;
    }

    public static function setup(
        string $csrf,
        string $error = '',
        array $databaseStatus = [],
        bool $allowAdminCreation = true
    ): string
    {
        $existingTableCount = max(0, (int) ($databaseStatus['existing_table_count'] ?? 0));
        $tableCount = max(1, (int) ($databaseStatus['table_count'] ?? 12));
        $schemaComplete = (bool) ($databaseStatus['schema_complete'] ?? false);
        $databaseStatusHtml = !$allowAdminCreation
            ? '<div class="alert alert-info">Ein Administratorkonto ist bereits vorhanden. Fehlende Anwendungstabellen werden ergänzt; vorhandene Daten bleiben erhalten.</div>'
            : ($schemaComplete
            ? '<div class="alert alert-info">Das aktuelle Datenbankschema wurde erkannt. Du kannst die vorhandenen Daten behalten oder alle Anwendungstabellen neu anlegen lassen.</div>'
            : ($existingTableCount === 0
            ? '<div class="alert alert-info">Es wurden noch keine Anwendungstabellen gefunden. Beim Fortfahren werden das Datenbankschema und die Standardressourcen angelegt.</div>'
            : '<div class="alert alert-info">Erkannte Anwendungstabellen: ' . $existingTableCount . ' von ' . $tableCount . '. Du kannst die vorhandenen Daten behalten oder alle Anwendungstabellen neu anlegen.</div>'));
        $databaseChoice = $existingTableCount === 0 || !$allowAdminCreation
            ? '<input type="hidden" name="schema_action" value="keep">'
            : '<fieldset class="mb-4"><legend class="h5">Datenbank</legend>
  <div class="form-check mb-2"><input class="form-check-input" type="radio" id="setup-keep" name="schema_action" value="keep" checked><label class="form-check-label" for="setup-keep">Vorhandene Daten behalten und fehlende Tabellen ergänzen</label></div>
  <div class="form-check mb-2"><input class="form-check-input" type="radio" id="setup-recreate" name="schema_action" value="recreate"><label class="form-check-label" for="setup-recreate">Anwendungstabellen neu anlegen</label></div>
  <div class="alert alert-warning">Beim Neuaufbau werden alle Benutzer, Buchungen und Ressourcen in den Anwendungstabellen unwiderruflich gelöscht.</div>
  <div class="form-check"><input class="form-check-input" type="checkbox" id="setup-confirm-recreate" name="confirm_recreate" value="1"><label class="form-check-label" for="setup-confirm-recreate">Ich bestätige, dass die vorhandenen Anwendungsdaten gelöscht werden dürfen.</label></div>
</fieldset>';

        $accountForm = $allowAdminCreation
            ? '<h2 class="h5">Erstes Administratorkonto</h2>
  <div class="mb-3"><label class="form-label" for="setup-name">Name</label><input class="form-control" id="setup-name" name="name" maxlength="241" required></div>
  <div class="mb-3"><label class="form-label" for="setup-team-name">Mannschaft (optional)</label><input class="form-control" id="setup-team-name" name="team_name" type="text" maxlength="120"></div>
  <div class="mb-3"><label class="form-label" for="setup-email">E-Mail (optional)</label><input class="form-control" id="setup-email" type="email" name="email" maxlength="254"><div class="form-text">Ohne E-Mail-Adresse erhält das Konto keine Benachrichtigungen und kann das Passwort nicht per E-Mail zurücksetzen.</div></div>
  <div class="mb-3"><label class="form-label" for="setup-username">Benutzername</label><input class="form-control" id="setup-username" name="username" minlength="3" maxlength="80" pattern="[a-zA-Z0-9][a-zA-Z0-9._-]{2,79}" autocomplete="username" required><div class="form-text">3–80 Zeichen: Buchstaben, Zahlen, Punkt, Bindestrich oder Unterstrich.</div></div>
  <div class="mb-3"><label class="form-label" for="setup-password">Passwort (mindestens 12 Zeichen)</label><input class="form-control" id="setup-password" type="password" name="password" minlength="12" maxlength="200" autocomplete="new-password" required></div>
  <div class="mb-3"><label class="form-label" for="setup-password-confirmation">Passwort wiederholen</label><input class="form-control" id="setup-password-confirmation" type="password" name="password_confirmation" minlength="12" maxlength="200" autocomplete="new-password" required><div class="form-text">Beide Passwörter müssen übereinstimmen.</div></div>'
            : '';
        $heading = $allowAdminCreation ? 'System einrichten' : 'Datenbankschema vervollständigen';
        $submitLabel = $allowAdminCreation ? 'Einrichten' : 'Vervollständigen';
        $exampleDataOption = '<fieldset class="mb-4"><legend class="h5">Optionale Beispieldaten</legend>
  <div class="form-check"><input class="form-check-input" type="checkbox" id="setup-example-bookings" name="seed_example_bookings" value="1"><label class="form-check-label" for="setup-example-bookings">Beispielbuchungen von Oktober 2026 bis März 2027 importieren</label></div>
  <div class="form-text">Importiert 437 bestätigte Buchungen, nur bei leerem Buchungsbestand. Vorhandene Buchungen werden weder geändert noch gelöscht. Der Datenbankbenutzer benötigt Stored-Procedure-Berechtigungen.</div>
</fieldset>';
        $description = $allowAdminCreation
            ? ($schemaComplete
                ? 'Das Datenbankschema ist bereits aktuell. Du kannst es beibehalten oder ausdrücklich neu aufsetzen.'
                : 'Der Assistent richtet bei Bedarf die Datenbank ein und erstellt das erste Administratorkonto.')
            : 'Der Assistent ergänzt fehlende Anwendungstabellen. Das vorhandene Administratorkonto und alle bestehenden Daten bleiben erhalten.';

        return '<section class="panel-card mx-auto p-4" style="max-width:680px"><h1 class="h3">' . $heading . '</h1>'
            . ($allowAdminCreation ? self::setupProgress(3) : '')
            . '<p>' . $description . ' Nach erfolgreicher Einrichtung wird dieser Assistent gesperrt.</p>' . $databaseStatusHtml . self::inlineError($error) . '
<form method="post" action="/?action=setup">
  <input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '">
  <h2 class="h5">Datenbankschema</h2>
  ' . $databaseChoice . '
  ' . $exampleDataOption . '
  ' . $accountForm . '
  <button class="btn btn-success" type="submit">' . $submitLabel . '</button>
</form></section>';
    }

    public static function invite(string $token, string $csrf, string $error = ''): string
    {
        return '<section class="panel-card mx-auto p-4" style="max-width:480px"><h1 class="h3">Konto einrichten</h1>' . self::inlineError($error) . '
<form method="post" action="/?action=invite-accept"><input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '"><input type="hidden" name="token" value="' . Security::escape($token) . '"><label class="form-label" for="new-password">Passwort (mindestens 12 Zeichen)</label><input id="new-password" class="form-control mb-3" type="password" name="password" minlength="12" maxlength="200" autocomplete="new-password" required><label class="form-label" for="new-password-confirmation">Passwort wiederholen</label><input id="new-password-confirmation" class="form-control mb-3" type="password" name="password_confirmation" minlength="12" maxlength="200" autocomplete="new-password" required><button class="btn btn-success" type="submit">Aktivieren</button></form></section>';
    }

    public static function forgot(string $csrf, string $error = ''): string
    {
        return '<section class="panel-card mx-auto p-4" style="max-width:480px"><h1 class="h3">Passwort zurücksetzen</h1>' . self::inlineError($error) . '
<form method="post" action="/?action=password-request"><input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '"><label class="form-label" for="reset-email">E-Mail</label><input id="reset-email" class="form-control mb-3" type="email" name="email" required><button class="btn btn-success" type="submit">Anfordern</button></form></section>';
    }

    public static function reset(string $token, string $csrf, string $error = ''): string
    {
        return '<section class="panel-card mx-auto p-4" style="max-width:480px"><h1 class="h3">Neues Passwort</h1>' . self::inlineError($error) . '
<form method="post" action="/?action=password-reset"><input type="hidden" name="_csrf" value="' . Security::escape($csrf) . '"><input type="hidden" name="token" value="' . Security::escape($token) . '"><label class="form-label" for="new-password">Passwort (mindestens 12 Zeichen)</label><input id="new-password" class="form-control mb-3" type="password" name="password" minlength="12" maxlength="200" autocomplete="new-password" required><label class="form-label" for="new-password-confirmation">Passwort wiederholen</label><input id="new-password-confirmation" class="form-control mb-3" type="password" name="password_confirmation" minlength="12" maxlength="200" autocomplete="new-password" required><button class="btn btn-success" type="submit">Speichern</button></form></section>';
    }

    public static function bookingTypes(array $types, string $csrf): string
    {
        $palette = BookingTypeService::palette();
        $renderColorPicker = static function (string $id, string $selected, string $formId) use ($palette): string {
            $selected = isset($palette[$selected]) ? $selected : 'black-light';
            $currentColor = $palette[$selected];
            $options = '';
            foreach ($palette as $code => $color) {
                $isSelected = $code === $selected ? 'true' : 'false';
                $escapedCode = Security::escape($code);
                $escapedLabel = Security::escape($color['label']);
                $escapedHex = Security::escape($color['hex']);
                $options .= '<button class="booking-type-color-option" type="button" data-booking-color-option'
                    . ' data-color-code="' . $escapedCode . '" data-color-label="' . $escapedLabel
                    . '" data-color-hex="' . $escapedHex . '" aria-label="' . $escapedLabel
                    . '" aria-pressed="' . $isSelected
                    . '"><span aria-hidden="true" style="--booking-type-color:' . $escapedHex . '"></span></button>';
            }
            $escapedId = Security::escape($id);
            $escapedFormId = Security::escape($formId);
            $escapedCurrentLabel = Security::escape($currentColor['label']);
            $escapedCurrentHex = Security::escape($currentColor['hex']);
            return '<div class="booking-type-color-picker" data-booking-color-picker>'
                . '<input type="hidden" id="' . $escapedId . '" name="color" form="' . $escapedFormId
                . '" value="' . Security::escape($selected) . '" data-booking-color-value>'
                . '<details class="booking-type-color-dropdown"><summary class="booking-type-color-current"'
                . ' data-booking-color-current aria-label="Kalenderfarbe: ' . $escapedCurrentLabel
                . '"><span aria-hidden="true" style="--booking-type-color:'
                . $escapedCurrentHex . '"></span></summary><div class="booking-type-color-options" role="group"'
                . ' aria-label="Verfügbare Kalenderfarben">' . $options . '</div></details></div>';
        };

        $rows = '';
        foreach ($types as $type) {
            $code = (string) $type['code'];
            $active = (bool) $type['is_active'];
            $escapedCode = Security::escape($code);
            $name = (string) $type['name'];
            $color = isset($palette[$type['color']]) ? (string) $type['color'] : 'black-light';
            $trainerRequestable = (bool) ($type['trainer_requestable'] ?? false);
            $colorHex = Security::escape($palette[$color]['hex']);
            $colorLabel = Security::escape($palette[$color]['label']);
            $rows .= '<tr><td data-label="Name">' . Security::escape($name) . '</td><td data-label="Kalenderfarbe"><span class="booking-type-color-preview"'
                . ' role="img" aria-label="Kalenderfarbe: ' . $colorLabel . '" title="' . $colorLabel
                . '" style="--booking-type-color:' . $colorHex . '"></span></td><td data-label="Status"><span class="booking-type-status'
                . ($active ? ' is-active' : ' is-archived') . '">' . ($active ? 'Aktiv' : 'Archiviert')
                . '</span></td><td data-label="Traineranfragen" data-trainer-requestable="' . ($trainerRequestable ? '1' : '0') . '"><span class="booking-type-status'
                . ($trainerRequestable ? ' is-active' : ' is-archived') . '">'
                . ($trainerRequestable ? 'Erlaubt' : 'Nicht erlaubt')
                . '</span></td><td class="booking-type-actions-cell" data-label="Aktionen"><div class="booking-type-actions">'
                . '<button type="button" class="btn btn-sm btn-outline-secondary" data-booking-type-edit'
                . ' data-booking-type-code="' . $escapedCode . '" data-booking-type-name="'
                . Security::escape($name) . '" data-booking-type-color="' . Security::escape($color)
                . '" data-booking-type-trainer-requestable="' . ($trainerRequestable ? '1' : '0')
                . '">Bearbeiten</button>'
                . '<form method="post" action="/?action=booking-type-status"><input type="hidden" name="_csrf" value="'
                . Security::escape($csrf) . '"><input type="hidden" name="code" value="' . $escapedCode
                . '"><input type="hidden" name="active" value="' . ($active ? '0' : '1')
                . '"><button class="btn btn-sm ' . ($active ? 'btn-outline-danger' : 'btn-success') . '" type="submit">'
                . ($active ? 'Archivieren' : 'Aktivieren') . '</button></form>'
                . '<form method="post" action="/?action=booking-type-remove" data-confirm-action="delete"'
                . ' data-confirm-item-name="' . Security::escape((string) $type['name']) . '">'
                . '<input type="hidden" name="_csrf" value="' . Security::escape($csrf)
                . '"><input type="hidden" name="code" value="' . $escapedCode
                . '"><button class="btn btn-sm btn-outline-danger" type="submit">Löschen</button></form></div></td></tr>';
        }

        if ($rows === '') {
            $rows = '<tr><td colspan="5" class="text-center text-secondary py-4">'
                . 'Es sind noch keine Buchungsarten angelegt.</td></tr>';
        }

        $newFormId = 'booking-type-create-form';
        return '<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">'
            . '<h1 class="h3 mb-0">Buchungsarten</h1></div>'
            . '<p class="text-secondary">Buchungsarten erscheinen als Kategorien in der Platzbelegung. Archivierte '
            . 'Arten können nicht mehr neu gebucht werden, bleiben aber bei vorhandenen Terminen sichtbar. Je Art lässt '
            . 'sich festlegen, ob Trainer Anfragen stellen dürfen. Beim Löschen '
            . 'werden ungenutzte Arten endgültig entfernt; bei bestehenden Terminen werden sie archiviert.</p>'
            . '<section class="panel-card p-3"><h2 class="h5">Alle Buchungsarten</h2><div class="table-responsive">'
            . '<table class="table align-middle mb-0 booking-type-table"><thead><tr><th scope="col">Name</th>'
            . '<th scope="col">Kalenderfarbe</th><th scope="col">Status</th>'
            . '<th scope="col">Traineranfragen</th>'
            . '<th scope="col" class="text-end">Aktionen</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div></section>'
            . '<dialog id="booking-type-edit-dialog" aria-labelledby="booking-type-edit-title">'
            . '<form method="post" action="/?action=booking-type-save" id="booking-type-edit-form">'
            . '<div class="dialog-header"><h2 id="booking-type-edit-title" class="h5 mb-0">Buchungsart bearbeiten</h2>'
            . '<button type="button" class="btn-close" aria-label="Schließen" data-dialog-close></button></div>'
            . '<div class="dialog-body"><input type="hidden" name="_csrf" value="'
            . Security::escape($csrf) . '"><input type="hidden" name="code">'
            . '<label class="form-label" for="booking-type-edit-name">Name</label>'
            . '<input class="form-control mb-3" id="booking-type-edit-name" name="name" maxlength="80" required>'
            . '<span class="form-label d-block">Kalenderfarbe</span>'
            . $renderColorPicker('booking-type-color-edit', 'green-medium', 'booking-type-edit-form')
            . '<div class="form-check mt-3"><input class="form-check-input" id="booking-type-edit-trainer-requestable"'
            . ' name="trainer_requestable" type="checkbox" value="1"><label class="form-check-label"'
            . ' for="booking-type-edit-trainer-requestable">Trainer dürfen Anfragen stellen</label></div>'
            . '</div><div class="dialog-footer"><button type="button" class="btn btn-outline-secondary" '
            . 'data-dialog-close>Abbrechen</button><button type="submit" class="btn btn-success">'
            . 'Speichern</button></div></form></dialog>'
            . '<section class="panel-card p-3 mt-3"><h2 class="h5">Buchungsart hinzufügen</h2>'
            . '<form id="' . $newFormId . '" method="post" action="/?action=booking-type-save">'
            . '<input type="hidden" name="_csrf" value="'
            . Security::escape($csrf) . '"><div class="row g-3 align-items-end">'
            . '<div class="col-md-5"><label class="form-label" for="booking-type-name-new">Name</label>'
            . '<input class="form-control" id="booking-type-name-new" name="name" maxlength="80" required></div>'
            . '<div class="col-md-4"><span class="form-label d-block">Kalenderfarbe</span>'
            . $renderColorPicker('booking-type-color-new', 'green-medium', $newFormId) . '</div>'
            . '<div class="col-md-3"><button class="btn btn-success" type="submit">Anlegen</button></div>'
            . '</div><div class="form-check mt-3"><input class="form-check-input"'
            . ' id="booking-type-new-trainer-requestable" name="trainer_requestable" type="checkbox"'
            . ' value="1" checked><label class="form-check-label" for="booking-type-new-trainer-requestable">'
            . 'Trainer dürfen Anfragen stellen</label></div></form></section>';
    }

    private static function requestStatusIcon(string $status, string $label): string
    {
        [$class, $path] = match ($status) {
            'confirmed', 'approved' => ['request-status-confirmed', '<path d="m5 10 3 3 7-7"/>'],
            'rejected' => ['request-status-rejected', '<path d="m6 6 8 8M14 6l-8 8"/>'],
            'pending' => ['request-status-open', '<circle cx="10" cy="10" r="6"/><path d="M10 6v4l3 2"/>'],
            default => ['request-status-open', '<path d="M5 10h10"/>'],
        };
        return '<span class="request-status-icon ' . $class . '" role="img" aria-label="'
            . Security::escape($label) . '" title="' . Security::escape($label) . '">'
            . '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2"'
            . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg></span>';
    }

    private static function requestCalendarButton(string $attributes, string $title): string
    {
        return '<button type="button" class="request-calendar-jump"'
            . ($attributes === ''
                ? ' disabled aria-label="Kein Kalendereintrag verfügbar" title="Kein Kalendereintrag verfügbar"'
                : $attributes . ' aria-label="Im Kalender anzeigen: ' . Security::escape($title) . '"')
            . '><svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7"'
            . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . '<rect x="3" y="4" width="14" height="13" rx="1.5"/><path d="M6 2v4M14 2v4M3 8h14M7 11h2M11 11h2M7 14h2"/></svg></button>';
    }

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            'pending' => 'Offen',
            'confirmed' => 'Bestätigt',
            'rejected' => 'Abgelehnt',
            'withdrawn' => 'Zurückgezogen',
            'skipped' => 'Ausgelassen (Konflikt)',
            default => $status,
        };
    }

    private static function inlineError(string $error): string
    {
        return $error === ''
            ? ''
            : '<div class="alert alert-danger" role="alert">' . Security::escape($error) . '</div>';
    }
}
