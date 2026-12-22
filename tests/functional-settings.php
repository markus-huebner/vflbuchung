<?php
declare(strict_types=1);

use App\BookingNotificationService;
use App\BookingService;
use App\Config;
use App\Database;
use App\DatabaseSetup;
use App\FunctionalSettings;
use App\Mailer;
use App\MailSender;
use App\SpielplusImport;
use App\Views;

require getcwd() . '/www/vendor/autoload.php';

function checkSettings(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$config = Config::fromEnvironment('/dev/null', '/dev/null');
checkSettings((bool) preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME')), 'A dedicated test database is required.');
$pdo = Database::connect($config);
(new DatabaseSetup($pdo))->initialize(false);
$settings = new FunctionalSettings($pdo);
$booking = $settings->get('booking');
checkSettings($booking['duration_default'] === 90 && $settings->get('calendar')['view'] === 'day', 'Defaults changed.');
checkSettings($settings->get('notifications')['retention_days'] === 180, 'Sent-mail retention must default to 180 days.');
$booking = array_replace($booking, ['duration_match' => 130, 'game_offset' => 20, 'import_young' => 70,
    'import_other' => 110, 'import_warmup' => 45, 'time_step' => 10]);
$settings->save('booking', $booking);
checkSettings($settings->get('booking') === $booking, 'Booking settings must persist.');
$settings->save('booking', $booking + ['durations' => ['external' => '105']]);
checkSettings(($settings->bookingDurations()['external'] ?? null) === 105, 'Individual booking type duration must persist.');
$settings->save('booking', $booking + ['durations' => ['external' => '']]);
checkSettings(!isset($settings->bookingDurations()['external']), 'Clearing a type duration must restore the default.');
foreach ([
    ['booking', array_replace($booking, ['game_offset' => 130])],
    ['booking', array_replace($booking, ['time_step' => 7])],
    ['booking', array_replace($booking, ['import_young' => 721])],
    ['booking', $booking + ['durations' => ['external' => '0']]],
    ['booking', $booking + ['durations' => ['unknown' => '100']]],
    ['calendar', ['view' => 'day', 'start_hour' => 20, 'end_hour' => 10]],
    ['notifications', ['digest_time' => '25:00', 'urgency_hours' => 48]],
] as [$group, $input]) {
    try {
        $settings->save($group, $input);
        throw new LogicException('Invalid settings were accepted.');
    } catch (RuntimeException $exception) {
        checkSettings($settings->get('booking') === $booking, 'Invalid input changed saved settings.');
    }
}
$importer = new SpielplusImport($pdo, new BookingService($pdo, new Mailer($config), $config));
$rows = SpielplusImport::parse("Mannschaftsart\tSpielstätte\tOrt\tSpieldatum\tUhrzeit\tSpielkennung\tHeimmannschaft\tGastmannschaft\n"
    . "E-Junioren\tSportzentrum\tKaufering\t03.10.2026\t18:00\t1\tHeim\tGast\n"
    . "Herren\tSportzentrum\tKaufering\t04.10.2026\t18:00\t2\tAndere\tGast\n");
$mapping = $importer->mappings($rows);
checkSettings($mapping[SpielplusImport::teamKey('Heim', 'E-Junioren')]['duration'] === 70
    && $mapping[SpielplusImport::teamKey('Andere', 'Herren')]['duration'] === 110
    && $mapping[SpielplusImport::teamKey('Heim', 'E-Junioren')]['warmup'] === 45,
    'SpielPlus must use configured defaults.');
$pdo->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)')
    ->execute([SpielplusImport::teamKey('Heim', 'E-Junioren'), '{"warmup":30,"duration":80}']);
checkSettings($importer->mappings($rows)[SpielplusImport::teamKey('Heim', 'E-Junioren')]['duration'] === 80,
    'Saved team-specific settings must override defaults.');

$pdo->exec("INSERT INTO users (username, name, email, role, status) VALUES ('settings-test', 'Test', 'settings@example.test', 'manager', 'active')");
$recipient = ['id' => (int) $pdo->lastInsertId(), 'name' => 'Test', 'email' => 'settings@example.test'];
$mailer = new class implements MailSender {
    public array $messages = [];
    public function send(string $recipient, string $subject, string $html, string $text): void
    {
        $this->messages[] = $subject;
    }
};
$service = new BookingNotificationService($pdo, $mailer, $config);
$future = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->modify('+100 hours')->format('Y-m-d H:i:s');
$service->notify($recipient, 'Alt', 'Alt', 'pitch', 'Test', $future);
$oldId = (int) $pdo->lastInsertId();
$oldTime = $pdo->query("SELECT digest_at FROM booking_notifications WHERE id = $oldId")->fetchColumn();
$settings->save('notifications', ['digest_time' => '09:35', 'urgency_hours' => 24, 'retention_days' => 180]);
$service = new BookingNotificationService($pdo, $mailer, $config);
$service->notify($recipient, 'Neu', 'Neu', 'pitch', 'Test', $future);
$newId = (int) $pdo->lastInsertId();
$newTime = $pdo->query("SELECT digest_at FROM booking_notifications WHERE id = $newId")->fetchColumn();
checkSettings($pdo->query("SELECT digest_at FROM booking_notifications WHERE id = $oldId")->fetchColumn() === $oldTime
    && substr((string) $newTime, 11) === '09:35:00', 'Only new digest entries should use the new time.');
$urgent = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->modify('+25 hours')->format('Y-m-d H:i:s');
$service->notify($recipient, 'Nicht dringend', 'Nicht dringend', 'pitch', 'Test', $urgent);
checkSettings($mailer->messages === [], 'Configured urgency must prevent premature immediate mail.');
checkSettings(str_contains(Views::functionalSettings('calendar', $settings->get('calendar'), 'csrf'), 'name="view"'),
    'Settings form missing.');
echo "Functional settings checks passed.\n";
