<?php
declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

final class FunctionalSettings
{
    private const DEFAULTS = [
        'booking' => [
            'duration_default' => 90, 'duration_match' => 150, 'duration_turnier' => 240,
            'duration_bus' => 300, 'game_offset' => 30,
            'import_young' => 90, 'import_other' => 120, 'import_warmup' => 60,
            'spielplus_contact_name' => '', 'spielplus_contact_email' => '',
        ],
        'notifications' => ['digest_time' => '16:00', 'urgency_hours' => 48, 'retention_days' => 180],
        'calendar' => ['view' => 'day', 'start_hour' => 10, 'end_hour' => 21],
    ];

    private const BOOKING_SECTIONS = [
        'booking' => ['duration_default', 'duration_match', 'duration_turnier', 'duration_bus', 'game_offset'],
        'spielplus' => ['import_young', 'import_other', 'import_warmup', 'spielplus_contact_name', 'spielplus_contact_email'],
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function get(string $group): array
    {
        return $this->readGroup($group, false);
    }

    private function readGroup(string $group, bool $forUpdate): array
    {
        if (!isset(self::DEFAULTS[$group])) {
            throw new RuntimeException('Die Einstellungsgruppe ist ungültig.');
        }
        $query = $this->pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?'
            . ($forUpdate ? ' FOR UPDATE' : ''));
        $query->execute(['functional_' . $group]);
        $stored = $query->fetchColumn();
        if ($stored === false) {
            return self::DEFAULTS[$group];
        }
        $values = json_decode((string) $stored, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($values)) {
            throw new RuntimeException('Die gespeicherten Einstellungen sind ungültig.');
        }
        return $this->validate($group, array_replace(self::DEFAULTS[$group], $values));
    }

    public function save(string $group, array $input): void
    {
        $this->write($group, $input, null);
    }

    public function saveBookingSection(string $section, array $input): void
    {
        if (!isset(self::BOOKING_SECTIONS[$section])) {
            throw new RuntimeException('Die Einstellungsgruppe ist ungültig.');
        }
        $this->write('booking', $input, $section);
    }

    private function write(string $group, array $input, ?string $section): void
    {
        $this->pdo->beginTransaction();
        try {
            if ($section !== null) {
                $keys = array_flip(self::BOOKING_SECTIONS[$section]);
                if (array_diff_key($keys, $input) !== []) {
                    throw new RuntimeException('Die Einstellungen sind unvollständig.');
                }
                $input = array_replace(
                    $this->readGroup('booking', true),
                    array_intersect_key($input, $keys),
                    $section === 'booking' && array_key_exists('durations', $input)
                        ? ['durations' => $input['durations']] : []
                );
            }
            $values = $this->validate($group, $input);
            $durations = [];
            if ($group === 'booking' && array_key_exists('durations', $input)) {
                if (!is_array($input['durations'])) {
                    throw new RuntimeException('Die Buchungsdauern sind ungültig.');
                }
                $types = $this->customBookingTypes();
                if (array_diff(array_keys($input['durations']), array_keys($types)) !== []) {
                    throw new RuntimeException('Die Buchungsart ist ungültig.');
                }
                foreach ($input['durations'] as $code => $value) {
                    if ($value === '') {
                        $durations[$code] = null;
                        continue;
                    }
                    $number = filter_var($value, FILTER_VALIDATE_INT);
                    if ($number === false || $number < 1 || $number > 10080) {
                        throw new RuntimeException('Die Buchungsdauer für „' . $types[$code] . '“ ist ungültig.');
                    }
                    $durations[$code] = $number;
                }
            }
            $query = $this->pdo->prepare(
                'INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
            );
            $query->execute(['functional_' . $group, json_encode($values, JSON_THROW_ON_ERROR)]);
            $delete = $this->pdo->prepare('DELETE FROM app_settings WHERE setting_key = ?');
            foreach ($durations as $code => $duration) {
                $key = 'functional_duration_' . substr(hash('sha256', $code), 0, 48);
                if ($duration === null) {
                    $delete->execute([$key]);
                } else {
                    $query->execute([$key, (string) $duration]);
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function customBookingTypes(): array
    {
        $types = [];
        foreach ((new BookingTypeService($this->pdo))->all() as $type) {
            if (!in_array($type['code'], ['training', 'match', 'turnier'], true)) {
                $types[$type['code']] = $type['name'];
            }
        }
        return $types;
    }

    public function bookingDurations(): array
    {
        $result = [];
        $query = $this->pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        foreach ($this->customBookingTypes() as $code => $name) {
            $query->execute(['functional_duration_' . substr(hash('sha256', $code), 0, 48)]);
            $value = $query->fetchColumn();
            if ($value !== false) {
                $duration = filter_var($value, FILTER_VALIDATE_INT);
                if ($duration === false || $duration < 1 || $duration > 10080) {
                    throw new RuntimeException('Die gespeicherte Buchungsdauer ist ungültig.');
                }
                $result[$code] = $duration;
            }
        }
        return $result;
    }

    private function validate(string $group, array $input): array
    {
        if (!isset(self::DEFAULTS[$group])) {
            throw new RuntimeException('Die Einstellungsgruppe ist ungültig.');
        }
        $values = [];
        foreach (self::DEFAULTS[$group] as $key => $default) {
            $value = $input[$key] ?? null;
            if (in_array($key, ['spielplus_contact_name', 'spielplus_contact_email'], true)) {
                if (!is_string($value)) {
                    throw new RuntimeException('Die SpielPlus-Kontaktdaten sind ungültig.');
                }
                $values[$key] = trim($value);
            } elseif ($key === 'digest_time') {
                if (!is_string($value)) {
                    throw new RuntimeException('Die Uhrzeiten der Sammelmail sind ungültig.');
                }
                $times = array_map('trim', explode(',', $value));
                foreach ($times as $time) {
                    if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
                        throw new RuntimeException('Bitte gültige Uhrzeiten im Format HH:MM eingeben und mit Kommas trennen.');
                    }
                }
                $times = array_values(array_unique($times));
                sort($times);
                $values[$key] = implode(', ', $times);
            } elseif ($key === 'view') {
                if (!in_array($value, ['day', 'week'], true)) {
                    throw new RuntimeException('Die Kalenderansicht ist ungültig.');
                }
                $values[$key] = $value;
            } else {
                $number = filter_var($value, FILTER_VALIDATE_INT);
                $min = in_array($key, ['game_offset', 'import_warmup', 'start_hour'], true) ? 0 : 1;
                $max = match ($key) {
                    'start_hour' => 23, 'end_hour' => 24, 'urgency_hours' => 720, 'retention_days' => 3650,
                    'game_offset' => 1439,
                    'import_warmup', 'import_young', 'import_other' => 720,
                    default => 10080,
                };
                if ($number === false || $number < $min || $number > $max) {
                    throw new RuntimeException('Der Wert für „' . $key . '“ ist ungültig.');
                }
                $values[$key] = $number;
            }
        }
        if ($group === 'calendar' && $values['start_hour'] >= $values['end_hour']) {
            throw new RuntimeException('Das Ende des Kalenderzeitraums muss nach dem Beginn liegen.');
        }
        if ($group === 'booking' && $values['game_offset'] >= $values['duration_match']) {
            throw new RuntimeException('Der Spielbeginn muss innerhalb der Platzbelegung liegen.');
        }
        if ($group === 'booking' && ($values['spielplus_contact_name'] !== '' || $values['spielplus_contact_email'] !== '')) {
            $values['spielplus_contact_name'] = AuthService::validateName($values['spielplus_contact_name']);
            $values['spielplus_contact_email'] = AuthService::normalizeEmail($values['spielplus_contact_email']);
        }
        return $values;
    }
}
