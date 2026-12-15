<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class SpielplusImport
{
    private const MAX_SIZE = 2097152;
    private const FIELDS = ['Mannschaftsart', 'Spielstätte', 'Ort', 'Spieldatum', 'Uhrzeit',
        'Spielkennung', 'Heimmannschaft', 'Gastmannschaft'];

    public function __construct(private readonly PDO $pdo, private readonly BookingService $bookings)
    {
    }

    public static function parse(string $contents): array
    {
        if ($contents === '' || strlen($contents) > self::MAX_SIZE) {
            throw new RuntimeException('Die Datei ist leer oder größer als 2 MB.');
        }
        if (str_starts_with($contents, "\xFF\xFE")) {
            $contents = mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($contents, "\xFE\xFF")) {
            $contents = mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16BE');
        } elseif (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        } elseif (!mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
        }
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new RuntimeException('Die Datei konnte nicht gelesen werden.');
        }
        fwrite($stream, $contents);
        rewind($stream);
        $firstLine = fgets($stream);
        rewind($stream);
        $delimiter = substr_count((string) $firstLine, "\t") >= substr_count((string) $firstLine, ';') ? "\t" : ';';
        $header = fgetcsv($stream, 0, $delimiter, '"', '');
        if ($header === false) {
            throw new RuntimeException('Die Datei enthält keine Kopfzeile.');
        }
        $columns = [];
        foreach (self::FIELDS as $field) {
            $index = array_search($field, array_map('trim', $header), true);
            if ($index === false) {
                throw new RuntimeException('Die Spalte „' . $field . '“ fehlt im SpielPlus-Export.');
            }
            $columns[$field] = $index;
        }
        $rows = [];
        while (($record = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if (count($record) === 1 && trim((string) $record[0]) === '') {
                continue;
            }
            if (count($rows) >= 5000) {
                throw new RuntimeException('Der Import ist auf 5000 Datensätze begrenzt.');
            }
            $row = [];
            foreach ($columns as $field => $index) {
                $row[$field] = trim((string) ($record[$index] ?? ''));
            }
            $row['status'] = self::status($row);
            $rows[] = $row;
        }
        fclose($stream);
        if ($rows === []) {
            throw new RuntimeException('Die Datei enthält keine Datensätze.');
        }
        return $rows;
    }

    private static function status(array $row): string
    {
        if (mb_stripos($row['Spielstätte'], 'verlegt') !== false) {
            return 'Spiel verlegt';
        }
        if (!self::isLocalGame($row)) {
            return 'Nicht in Kaufering';
        }
        if (self::duration($row['Mannschaftsart']) === null) {
            return 'Altersklasse nicht erkannt';
        }
        $date = DateTimeImmutable::createFromFormat('!d.m.Y H:i', $row['Spieldatum'] . ' ' . $row['Uhrzeit'], new DateTimeZone('Europe/Berlin'));
        if ($date === false || $date->format('d.m.Y H:i') !== $row['Spieldatum'] . ' ' . $row['Uhrzeit']) {
            return 'Datum oder Uhrzeit ungültig';
        }
        if ($row['Heimmannschaft'] === '' || $row['Gastmannschaft'] === '') {
            return 'Mannschaftsangaben fehlen';
        }
        return 'Importieren';
    }

    private static function isLocalGame(array $row): bool
    {
        return mb_strtolower(trim($row['Ort'])) === 'kaufering';
    }

    private static function gameKey(array $row): ?string
    {
        $id = trim($row['Spielkennung']);
        return $id === '' ? null : hash('sha256', mb_strtolower($id));
    }

    private static function sourceData(array $row): array
    {
        return array_intersect_key($row, array_flip(self::FIELDS));
    }

    private static function changes(array $row, array $original): array
    {
        $changes = [];
        foreach (self::FIELDS as $field) {
            if ($field !== 'Spielkennung' && array_key_exists($field, $original) && $row[$field] !== $original[$field]) {
                $changes[$field] = ['old' => $original[$field], 'new' => $row[$field]];
            }
        }
        return $changes;
    }

    public function classify(array $rows): array
    {
        $keys = [];
        foreach ($rows as &$row) {
            unset($row['changes'], $row['pitch_before'], $row['booking_before'], $row['booking_preview'], $row['occurrence_id'], $row['group_id']);
            $row['status'] = self::status($row);
            if ($row['status'] === 'Importieren' && ($key = self::gameKey($row)) !== null) {
                $keys[$key] = true;
            }
        }
        unset($row);
        $teams = $this->mappings($rows);
        $imported = [];
        foreach (array_chunk(array_keys($keys), 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $query = $this->pdo->prepare("SELECT game_key, source_data, occurrence_id FROM spielplus_import_keys WHERE game_key IN ({$placeholders})");
            $query->execute($chunk);
            foreach ($query->fetchAll() as $item) {
                $imported[$item['game_key']] = $item;
            }
        }
        $occurrences = [];
        foreach (array_chunk(array_values(array_unique(array_column($imported, 'occurrence_id'))), 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $query = $this->pdo->prepare("SELECT o.id, o.group_id, o.title, o.starts_at, o.ends_at, o.game_start_time, a.resource_id, r.name
                FROM booking_occurrences o
                LEFT JOIN booking_resource_assignments a ON a.occurrence_id = o.id AND a.status = 'confirmed'
                LEFT JOIN resources r ON r.id = a.resource_id
                WHERE o.id IN ({$placeholders}) ORDER BY a.resource_id");
            $query->execute($chunk);
            foreach ($query->fetchAll() as $item) {
                $id = (string) $item['id'];
                if (!isset($occurrences[$id])) {
                    $occurrences[$id] = ['booking' => $item, 'pitches' => []];
                }
                if ($item['resource_id'] !== null) {
                    $occurrences[$id]['pitches'][] = $item;
                }
            }
        }
        $resourceNames = $this->pdo->query("SELECT id, name FROM resources")->fetchAll(PDO::FETCH_KEY_PAIR);
        $seen = [];
        foreach ($rows as &$row) {
            if ($row['status'] !== 'Importieren' || ($key = self::gameKey($row)) === null) {
                continue;
            }
            if (isset($seen[$key])) {
                $row['status'] = 'Duplikat in der Datei';
            } elseif (array_key_exists($key, $imported)) {
                $item = $imported[$key];
                $row['occurrence_id'] = (int) $item['occurrence_id'];
                if (!isset($occurrences[(string) $item['occurrence_id']])) {
                    throw new RuntimeException('Ein importiertes Spiel wurde inzwischen entfernt. Bitte lade die Vorschau erneut.');
                }
                $row['group_id'] = (int) $occurrences[(string) $item['occurrence_id']]['booking']['group_id'];
                $original = $item['source_data'] === null ? null : json_decode($item['source_data'], true, 512, JSON_THROW_ON_ERROR);
                $changes = $original === null ? [] : self::changes($row, $original);
                $team = $teams[self::teamKey($row['Heimmannschaft'], $row['Mannschaftsart'])] ?? null;
                if ($team !== null && $team['configured']) {
                    $current = $occurrences[(string) $item['occurrence_id']]['booking'];
                    $zone = new DateTimeZone('Europe/Berlin');
                    $row['booking_before'] = [
                        'title' => $current['title'],
                        'starts_at' => Recurrence::fromDatabase($current['starts_at'])->setTimezone($zone)->format('Y-m-d\TH:i'),
                        'ends_at' => Recurrence::fromDatabase($current['ends_at'])->setTimezone($zone)->format('Y-m-d\TH:i'),
                        'game_start_time' => substr((string) $current['game_start_time'], 0, 5),
                    ];
                    $expected = self::bookingData($original ?? $row, $team);
                    $proposed = self::bookingData($row, $team);
                    if ($expected !== null && $proposed !== null) {
                        foreach (['title' => 'Buchungstitel', 'starts_at' => 'Belegungsbeginn', 'ends_at' => 'Belegungsende',
                            'game_start_time' => 'Anstoß (Buchung)'] as $field => $label) {
                            if ($row['booking_before'][$field] !== $expected[$field]) {
                                $old = $row['booking_before'][$field];
                                $new = $proposed[$field];
                                if (in_array($field, ['starts_at', 'ends_at'], true)) {
                                    $old = (new DateTimeImmutable($old))->format('d.m.Y H:i');
                                    $new = (new DateTimeImmutable($new))->format('d.m.Y H:i');
                                }
                                $changes[$label] = ['old' => $old, 'new' => $new];
                            }
                        }
                    }
                    $oldPitches = $occurrences[(string) $item['occurrence_id']]['pitches'] ?? [];
                    $oldIds = array_map('strval', array_column($oldPitches, 'resource_id'));
                    $newIds = $team['ids'];
                    sort($oldIds, SORT_NUMERIC);
                    sort($newIds, SORT_NUMERIC);
                    $row['pitch_before'] = $oldIds;
                    if ($oldIds !== $newIds) {
                        $changes['Plätze'] = [
                            'old' => implode(', ', array_column($oldPitches, 'name')) ?: 'Keine',
                            'new' => implode(', ', array_map(static fn(string $id): string => $resourceNames[$id] ?? ('#' . $id), $newIds)) ?: 'Keine',
                        ];
                        if (count($changes) === 1) {
                            $row['booking_preview'] = $row['booking_before'];
                        }
                    }
                }
                $row['status'] = $changes === [] ? 'Bereits importiert' : 'Geändert';
                $row['changes'] = $changes;
                $seen[$key] = true;
            } else {
                $seen[$key] = true;
            }
        }
        unset($row);
        return $rows;
    }

    private static function duration(string $age): ?int
    {
        if (preg_match('/^([A-G])\s*-\s*Junior(?:en|innen)$/iu', $age, $match) === 1) {
            return in_array(strtoupper($match[1]), ['E', 'F', 'G'], true) ? 90 : 120;
        }
        return in_array(mb_strtolower($age), ['herren', 'frauen'], true) ? 120 : null;
    }

    public static function teamKey(string $team, string $age): string
    {
        return 'sp_pair_' . substr(hash('sha256', mb_strtolower(trim($age)) . "\0" . mb_strtolower(trim($team))), 0, 40);
    }

    public static function bookingData(array $row, ?array $timing = null): ?array
    {
        $duration = $timing['duration'] ?? self::duration($row['Mannschaftsart']);
        $warmup = $timing['warmup'] ?? 60;
        $value = $row['Spieldatum'] . ' ' . $row['Uhrzeit'];
        $kickoff = DateTimeImmutable::createFromFormat('!d.m.Y H:i', $value, new DateTimeZone('Europe/Berlin'));
        if ($duration === null || $kickoff === false || $kickoff->format('d.m.Y H:i') !== $value) {
            return null;
        }
        $home = $timing['internal_name'] ?? $row['Heimmannschaft'];
        $away = $row['Gastmannschaft'];
        $available = 177;
        if (mb_strlen($home) + mb_strlen($away) > $available) {
            $homeLimit = min(mb_strlen($home), max((int) ceil($available / 2), $available - mb_strlen($away)));
            $home = mb_substr($home, 0, $homeLimit);
            $away = mb_substr($away, 0, $available - mb_strlen($home));
        }
        return [
            'event_type' => 'match',
            'resource_mode' => 'pitch',
            'title' => trim($home . ' / ' . $away),
            'game_start_time' => $kickoff->format('H:i'),
            'starts_at' => $kickoff->modify('-' . $warmup . ' minutes')->format('Y-m-d\TH:i'),
            'ends_at' => $kickoff->modify('+' . $duration . ' minutes')->format('Y-m-d\TH:i'),
        ];
    }

    public function mappings(array $rows): array
    {
        $teams = [];
        foreach ($rows as $row) {
            if (self::isLocalGame($row) && $row['Heimmannschaft'] !== '') {
                $key = self::teamKey($row['Heimmannschaft'], $row['Mannschaftsart']);
                $teams[$key] = ['team' => $row['Heimmannschaft'], 'age' => $row['Mannschaftsart'],
                    'ids' => [], 'warmup' => 60, 'duration' => self::duration($row['Mannschaftsart']),
                    'internal_name' => mb_substr($row['Heimmannschaft'], 0, 180)];
            }
        }
        $query = $this->pdo->prepare('SELECT setting_value FROM app_settings WHERE LEFT(setting_key, ?) = ? ORDER BY setting_key');
        $exists = $this->pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        foreach ($teams as $key => &$team) {
            $exists->execute([$key]);
            $stored = $exists->fetchColumn();
            if ($stored !== false && $stored !== '') {
                $timing = json_decode((string) $stored, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($timing) || !isset($timing['warmup'], $timing['duration'])) {
                    throw new RuntimeException('Die gespeicherten Spielzeiten sind ungültig.');
                }
                $team['warmup'] = self::minutes($timing['warmup'], 0, 'Warm-up-Dauer');
                $team['duration'] = self::minutes($timing['duration'], 1, 'Spieldauer');
                if (isset($timing['internal_name'])) {
                    $team['internal_name'] = self::internalName($timing['internal_name']);
                }
            }
            $exists->execute(['sp_name_' . substr($key, strlen('sp_pair_'))]);
            $name = $exists->fetchColumn();
            if ($name !== false) {
                $team['internal_name'] = self::internalName($name);
            }
            $prefix = ($stored !== false
                ? $key
                : 'sp_team_' . substr(hash('sha256', mb_strtolower(trim($team['team']))), 0, 40)) . '_';
            $query->execute([strlen($prefix), $prefix]);
            $team['ids'] = array_map('strval', $query->fetchAll(PDO::FETCH_COLUMN));
            $team['configured'] = $stored !== false || $team['ids'] !== [];
        }
        unset($team);
        return $teams;
    }

    private function validatePitches(array $ids, bool $requirePitch): void
    {
        if ($requirePitch && $ids === []) {
            throw new RuntimeException('Bitte wähle für jede Mannschaft mindestens einen aktiven Platz aus.');
        }
        $resources = $this->pdo->query("SELECT r.id FROM resources r JOIN resource_categories c ON c.id = r.category_id
            WHERE c.code = 'pitch' AND r.is_active = 1 AND r.is_booking_pitch = 0")->fetchAll(PDO::FETCH_COLUMN);
        $validIds = array_map('strval', $resources);
        foreach ($ids as $id) {
            if (!is_string($id) || !in_array($id, $validIds, true)) {
                throw new RuntimeException('Bitte wähle für jede Mannschaft nur aktive Plätze aus.');
            }
        }
        if (count($ids) !== count(array_unique($ids))) {
            throw new RuntimeException('Ein Platz darf pro Mannschaft nur einmal ausgewählt werden.');
        }
    }

    private static function minutes(mixed $value, int $min, string $label): int
    {
        $minutes = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => 720]]);
        if ($minutes === false) {
            throw new RuntimeException($label . ' muss zwischen ' . $min . ' und 720 Minuten liegen.');
        }
        return $minutes;
    }

    private static function internalName(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > 180
            || preg_match('/[\r\n\x00-\x1f]/u', $value)) {
            throw new RuntimeException('Der interne Mannschaftsname muss zwischen 1 und 180 Zeichen lang sein und darf keine Steuerzeichen enthalten.');
        }
        return trim($value);
    }

    private function storeMapping(string $key, array $ids, int $warmup, int $duration, string $internalName): void
    {
        $save = $this->pdo->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        $prefix = $key . '_';
        $this->pdo->prepare('DELETE FROM app_settings WHERE LEFT(setting_key, ?) = ?')->execute([strlen($prefix), $prefix]);
        $save->execute([$key, json_encode(['warmup' => $warmup, 'duration' => $duration], JSON_THROW_ON_ERROR)]);
        $save->execute(['sp_name_' . substr($key, strlen('sp_pair_')), self::internalName($internalName)]);
        foreach ($ids as $id) {
            $save->execute([$prefix . $id, $id]);
        }
    }

    public function saveMapping(array $rows, string $key, array $ids, mixed $warmup, mixed $duration, mixed $internalName): array
    {
        if (!isset($this->mappings($rows)[$key])) {
            throw new RuntimeException('Die Mannschaft ist nicht in der aktuellen Vorschau enthalten.');
        }
        $this->validatePitches($ids, false);
        $warmup = self::minutes($warmup, 0, 'Warm-up-Dauer');
        $duration = self::minutes($duration, 1, 'Spieldauer');
        $internalName = self::internalName($internalName);
        $this->pdo->beginTransaction();
        try {
            $this->storeMapping($key, $ids, $warmup, $duration, $internalName);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        $previews = [];
        foreach ($rows as $index => $row) {
            if (in_array($row['status'], ['Importieren', 'Geändert'], true) && self::teamKey($row['Heimmannschaft'], $row['Mannschaftsart']) === $key) {
                $booking = $row['booking_preview'] ?? self::bookingData($row, ['warmup' => $warmup, 'duration' => $duration, 'internal_name' => $internalName]);
                $previews[$index] = [
                    'start' => (new DateTimeImmutable($booking['starts_at']))->format('d.m.Y H:i'),
                    'end' => (new DateTimeImmutable($booking['ends_at']))->format('d.m.Y H:i'),
                    'title' => $booking['title'],
                    'truncated' => !isset($row['booking_preview']) && mb_strlen($internalName . ' / ' . $row['Gastmannschaft']) > 180,
                ];
            }
        }
        return $previews;
    }

    public function import(array $rows, array $mapping, array $actor, array $selection): int
    {
        if (!in_array($actor['role'], ['admin', 'manager'], true)) {
            throw new RuntimeException('Für den Import fehlen die Rechte.');
        }
        if ($selection === []) {
            throw new RuntimeException('Bitte wähle mindestens ein Spiel für den Import aus.');
        }
        $previewRows = $rows;
        $rows = $this->classify($rows);
        $selectedRows = [];
        foreach ($selection as $value) {
            if (!is_string($value) || !ctype_digit($value)
                || (string) (int) $value !== $value || !isset($rows[(int) $value])
                || isset($selectedRows[(int) $value])
                || !in_array($rows[(int) $value]['status'], ['Importieren', 'Geändert'], true)) {
                throw new RuntimeException('Die Spielauswahl ist ungültig oder enthält bereits importierte Spiele. Bitte prüfe die aktualisierte Vorschau.');
            }
            if (($previewRows[(int) $value]['status'] ?? null) !== $rows[(int) $value]['status']
                || ($previewRows[(int) $value]['changes'] ?? []) !== ($rows[(int) $value]['changes'] ?? [])
                || ($previewRows[(int) $value]['occurrence_id'] ?? null) !== ($rows[(int) $value]['occurrence_id'] ?? null)
                || ($previewRows[(int) $value]['pitch_before'] ?? null) !== ($rows[(int) $value]['pitch_before'] ?? null)
                || ($previewRows[(int) $value]['booking_before'] ?? null) !== ($rows[(int) $value]['booking_before'] ?? null)
                || ($previewRows[(int) $value]['booking_preview'] ?? null) !== ($rows[(int) $value]['booking_preview'] ?? null)) {
                throw new RuntimeException('Die Spielvorschau ist nicht mehr aktuell. Bitte prüfe die Änderungen erneut.');
            }
            $selectedRows[(int) $value] = $rows[(int) $value];
        }
        $teams = $this->mappings($selectedRows);
        foreach ($teams as $key => &$team) {
            $ids = $mapping[$key] ?? [];
            if (!is_array($ids)) {
                throw new RuntimeException('Die Platzauswahl ist ungültig.');
            }
            $this->validatePitches($ids, true);
            $savedIds = $team['ids'];
            $postedIds = $ids;
            sort($savedIds, SORT_NUMERIC);
            sort($postedIds, SORT_NUMERIC);
            foreach ($selectedRows as $selectedRow) {
                if (isset($selectedRow['changes']['Plätze'])
                    && self::teamKey($selectedRow['Heimmannschaft'], $selectedRow['Mannschaftsart']) === $key
                    && $savedIds !== $postedIds) {
                    throw new RuntimeException('Die Platzzuordnung ist nicht mehr aktuell. Bitte prüfe die Vorschau erneut.');
                }
            }
            $team['ids'] = $ids;
        }
        unset($team);
        uasort($selectedRows, static fn(array $a, array $b): int =>
            ($a['group_id'] ?? PHP_INT_MAX) <=> ($b['group_id'] ?? PHP_INT_MAX));
        $this->pdo->beginTransaction();
        try {
            foreach ($teams as $key => $team) {
                $this->storeMapping($key, $team['ids'], $team['warmup'], $team['duration'], $team['internal_name']);
            }
            $count = 0;
            $markImport = $this->pdo->prepare('UPDATE booking_occurrences SET is_spielplus_import = 1 WHERE id = ?');
            $saveKey = $this->pdo->prepare('INSERT INTO spielplus_import_keys (game_key, occurrence_id, source_data) VALUES (?, ?, ?)');
            $lockKey = $this->pdo->prepare('SELECT occurrence_id, source_data FROM spielplus_import_keys WHERE game_key = ? FOR UPDATE');
            $lockGroup = $this->pdo->prepare('SELECT id FROM booking_groups WHERE id = ? FOR UPDATE');
            $lockOccurrence = $this->pdo->prepare('SELECT id FROM booking_occurrences WHERE id = ? AND group_id = ? FOR UPDATE');
            $updateKey = $this->pdo->prepare('UPDATE spielplus_import_keys SET source_data = ? WHERE game_key = ?');
            foreach ($selectedRows as $row) {
                $team = $teams[self::teamKey($row['Heimmannschaft'], $row['Mannschaftsart'])];
                $booking = self::bookingData($row, $team);
                if ($booking === null) {
                    throw new RuntimeException('Ein Spiel enthält ungültige Termindaten. Bitte lade die Datei erneut.');
                }
                $booking['resource_ids'] = $team['ids'];
                $key = self::gameKey($row);
                $source = json_encode(self::sourceData($row), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                if ($row['status'] === 'Geändert') {
                    $lockGroup->execute([$row['group_id']]);
                    $lockOccurrence->execute([$row['occurrence_id'], $row['group_id']]);
                    if ($lockGroup->fetchColumn() === false || $lockOccurrence->fetchColumn() === false) {
                        throw new RuntimeException('Das Spiel wurde inzwischen entfernt. Bitte prüfe die aktualisierte Vorschau.');
                    }
                    $lockKey->execute([$key]);
                    $existing = $lockKey->fetch();
                    if ($existing === false || (int) $existing['occurrence_id'] !== $row['occurrence_id']) {
                        throw new RuntimeException('Das Spiel wurde inzwischen entfernt. Bitte prüfe die aktualisierte Vorschau.');
                    }
                    $original = $existing === false || $existing['source_data'] === null ? null
                        : json_decode($existing['source_data'], true, 512, JSON_THROW_ON_ERROR);
                    $sourceChanges = $row['changes'];
                    unset($sourceChanges['Plätze'], $sourceChanges['Buchungstitel'], $sourceChanges['Belegungsbeginn'],
                        $sourceChanges['Belegungsende'], $sourceChanges['Anstoß (Buchung)']);
                    if (($original === null && $sourceChanges !== []) || ($original !== null && self::changes($row, $original) !== $sourceChanges)) {
                        throw new RuntimeException('Das Spiel wurde inzwischen geändert. Bitte prüfe die aktualisierte Vorschau.');
                    }
                    $details = $this->bookings->editableOccurrence((int) $existing['occurrence_id'], $actor);
                    if (isset($row['pitch_before'])) {
                        $currentIds = array_map('strval', $details['resource_ids']);
                        sort($currentIds, SORT_NUMERIC);
                        if ($currentIds !== $row['pitch_before']) {
                            throw new RuntimeException('Die Platzzuordnung wurde inzwischen geändert. Bitte prüfe die aktualisierte Vorschau.');
                        }
                    }
                    $currentPreview = [
                        'title' => $details['title'],
                        'starts_at' => (new DateTimeImmutable($details['start']))->format('Y-m-d\TH:i'),
                        'ends_at' => (new DateTimeImmutable($details['end']))->format('Y-m-d\TH:i'),
                        'game_start_time' => substr((string) $details['game_start_time'], 0, 5),
                    ];
                    if (isset($row['booking_before']) && $currentPreview !== $row['booking_before']) {
                        throw new RuntimeException('Die Buchung wurde inzwischen geändert. Bitte prüfe die aktualisierte Vorschau.');
                    }
                    if ($sourceChanges === [] && !isset($row['changes']['Buchungstitel']) && !isset($row['changes']['Belegungsbeginn'])
                        && !isset($row['changes']['Belegungsende']) && !isset($row['changes']['Anstoß (Buchung)'])) {
                        $booking['title'] = $details['title'];
                        $booking['game_start_time'] = substr((string) $details['game_start_time'], 0, 5);
                        $booking['starts_at'] = (new DateTimeImmutable($details['start']))->format('Y-m-d\TH:i');
                        $booking['ends_at'] = (new DateTimeImmutable($details['end']))->format('Y-m-d\TH:i');
                        $booking['event_type'] = $details['event_type'];
                    }
                    $booking['private_notes'] = $details['private_notes'];
                    $booking['team_name'] = $details['team_name'];
                    $booking['cabin_rows'] = array_map(static fn(array $cabin): array => [
                        'id' => (string) $cabin['id'], 'name' => '', 'label' => $cabin['label'] ?? '',
                    ], $details['cabins_detail']);
                    $this->bookings->editOccurrence((int) $existing['occurrence_id'], $booking, $actor);
                    if ($original !== null) {
                        $updateKey->execute([$source, $key]);
                    }
                    $count++;
                    continue;
                }
                $result = $this->bookings->create($booking, $actor);
                $markImport->execute([$result['occurrence_id']]);
                if ($key !== null) {
                    try {
                        $saveKey->execute([$key, $result['occurrence_id'], $source]);
                    } catch (PDOException $exception) {
                        if (($exception->errorInfo[1] ?? null) === 1062) {
                            throw new RuntimeException('Ein ausgewähltes Spiel wurde inzwischen importiert. Bitte prüfe die aktualisierte Vorschau.', 0, $exception);
                        }
                        throw $exception;
                    }
                }
                $count++;
            }
            $this->pdo->commit();
            return $count;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
