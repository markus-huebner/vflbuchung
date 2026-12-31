<?php
declare(strict_types=1);

use App\BookingNotificationService;
use App\BookingService;
use App\Application;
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
if (($argv[1] ?? '') === '--clear-spielplus-mappings') {
    $_SESSION['user_id'] = (int) $argv[2];
    $_SESSION['_auth_password_hash'] = 'test-hash';
    $_SESSION['csrf_token'] = 'test-token';
    $_POST = ['_csrf' => 'test-token'];
    (new ReflectionMethod(Application::class, 'handleAction'))->invoke(
        new Application($config, $pdo), 'spielplus-mappings-clear'
    );
    throw new RuntimeException('The reset action did not redirect.');
}
(new DatabaseSetup($pdo))->initialize(false);
$settings = new FunctionalSettings($pdo);
$booking = $settings->get('booking');
checkSettings($booking['duration_default'] === 90 && $settings->get('calendar')['view'] === 'day', 'Defaults changed.');
checkSettings($booking['spielplus_contact_name'] === '' && $booking['spielplus_contact_email'] === '',
    'The SpielPlus contact must initially be unconfigured.');
checkSettings($settings->get('notifications')['retention_days'] === 180, 'Sent-mail retention must default to 180 days.');
$booking = array_replace($booking, ['duration_match' => 130, 'game_offset' => 20, 'import_young' => 70,
    'import_other' => 110, 'import_warmup' => 45]);
$document = new DOMDocument();
$document->loadHTML('<?xml encoding="UTF-8">'
    . Views::functionalSettings('booking', $booking, 'csrf', ['external' => 'Extern'], ['external' => 105]),
    LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($document);
foreach ([
    'Buchungsdauern' => ['duration_default', 'duration_match', 'duration_turnier', 'duration_bus', 'game_offset', 'durations[external]'],
    'SpielPlus-verantwortliche Person' => ['spielplus_contact_name', 'spielplus_contact_email'],
    'SpielPlus' => ['import_young', 'import_other', 'import_warmup'],
] as $legend => $names) {
    foreach ($names as $name) {
        checkSettings($xpath->query('//fieldset[legend="' . $legend . '"]//*[@name="' . $name . '"]'
            . '/ancestor::div[contains(concat(" ", normalize-space(@class), " "), " col-md-6 ")]')->length === 1,
            "Setting $name must appear in its responsive $legend group.");
    }
    checkSettings($xpath->query('//fieldset[legend="Buchungsdauern"]/following-sibling::fieldset[1]'
        . '[legend="SpielPlus-verantwortliche Person"]/following-sibling::fieldset[1][legend="SpielPlus"]')->length === 1,
        'The SpielPlus contact section must follow booking durations and precede the import settings.');
}
checkSettings($xpath->query('//input[@name="durations[external]"][@value="105"]')->length === 1
    && $xpath->query('//*[@name="time_step"]')->length === 0,
    'Grouping must preserve custom durations without exposing a configurable time step.');
checkSettings($xpath->query('//input[@name="spielplus_contact_name"][@type="text"]')->length === 1
    && $xpath->query('//input[@name="spielplus_contact_email"][@type="email"]')->length === 1,
    'The SpielPlus contact must have name and email fields.');
checkSettings($xpath->query('//form[@action="/?action=spielplus-mappings-clear"][@method="post"]'
    . '[@data-confirm-action="spielplus-reset"]/input[@name="_csrf"][@value="csrf"]')->length === 1,
    'The booking settings must provide a separate CSRF-protected confirmation form.');
checkSettings(!str_contains(Views::functionalSettings('calendar', $settings->get('calendar'), 'csrf'), 'spielplus-mappings-clear'),
    'The reset action must only appear in booking settings.');
$pdo->prepare(
    'INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)
     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
)->execute(['functional_booking', json_encode(array_diff_key($booking, array_flip([
    'spielplus_contact_name', 'spielplus_contact_email',
])) + ['time_step' => 10], JSON_THROW_ON_ERROR)]);
checkSettings($settings->get('booking') === $booking, 'Legacy time-step values must not affect booking settings.');
$settings->save('booking', $booking + ['time_step' => 5]);
checkSettings($settings->get('booking') === $booking, 'Submitted time-step values must not change booking settings.');
$settings->save('booking', $booking);
checkSettings($settings->get('booking') === $booking, 'Booking settings must persist.');
$settings->save('booking', $booking + ['durations' => ['external' => '105']]);
checkSettings(($settings->bookingDurations()['external'] ?? null) === 105, 'Individual booking type duration must persist.');
$settings->save('booking', $booking + ['durations' => ['external' => '']]);
checkSettings(!isset($settings->bookingDurations()['external']), 'Clearing a type duration must restore the default.');
$settings->save('booking', array_replace($booking, [
    'spielplus_contact_name' => '  Anna <Beispiel>  ', 'spielplus_contact_email' => '  ANNA@EXAMPLE.TEST  ',
]));
$booking = array_replace($booking, [
    'spielplus_contact_name' => 'Anna <Beispiel>', 'spielplus_contact_email' => 'anna@example.test',
]);
checkSettings($settings->get('booking') === $booking, 'The SpielPlus contact must be normalized and persisted.');
$contactHtml = Views::functionalSettings('booking', $settings->get('booking'), 'csrf');
checkSettings(str_contains($contactHtml, 'value="Anna &lt;Beispiel&gt;"')
    && str_contains($contactHtml, 'value="anna@example.test"'),
    'The SpielPlus contact must be displayed with escaped values.');
foreach ([
    ['booking', array_replace($booking, ['game_offset' => 130])],
    ['booking', array_replace($booking, ['import_young' => 721])],
    ['booking', $booking + ['durations' => ['external' => '0']]],
    ['booking', $booking + ['durations' => ['unknown' => '100']]],
    ['booking', array_replace($booking, ['spielplus_contact_name' => ''])],
    ['booking', array_replace($booking, ['spielplus_contact_email' => ''])],
    ['booking', array_replace($booking, ['spielplus_contact_email' => 'invalid'])],
    ['booking', array_replace($booking, ['spielplus_contact_name' => str_repeat('a', 242)])],
    ['booking', array_replace($booking, ['spielplus_contact_email' => ['invalid']])],
    ['calendar', ['view' => 'day', 'start_hour' => 20, 'end_hour' => 10]],
    ['notifications', ['digest_time' => '25:00', 'urgency_hours' => 48]],
    ['notifications', ['digest_time' => '09:00,', 'urgency_hours' => 48, 'retention_days' => 180]],
    ['notifications', ['digest_time' => '', 'urgency_hours' => 48, 'retention_days' => 180]],
] as [$group, $input]) {
    try {
        $settings->save($group, $input);
        throw new LogicException('Invalid settings were accepted.');
    } catch (RuntimeException $exception) {
        checkSettings($settings->get('booking') === $booking, 'Invalid input changed saved settings.');
    }
}
$settings->save('booking', array_replace($booking, ['spielplus_contact_name' => '', 'spielplus_contact_email' => '']));
checkSettings($settings->get('booking')['spielplus_contact_name'] === ''
    && $settings->get('booking')['spielplus_contact_email'] === '', 'The contact must be removable.');
$settings->save('booking', $booking);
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

$pdo->exec("INSERT INTO users (username, name, email, role, status, password_hash) VALUES ('settings-test', 'Test', 'settings@example.test', 'manager', 'active', 'test-hash')");
$recipient = ['id' => (int) $pdo->lastInsertId(), 'name' => 'Test', 'email' => 'settings@example.test'];
$pdo->exec("INSERT INTO users (username, name, role, status, password_hash) VALUES ('settings-admin', 'Admin', 'admin', 'active', 'test-hash')");
$adminId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO teams (name, is_active) VALUES ('Reset-Team', 1)");
$teamId = (string) $pdo->lastInsertId();
$pitchId = (string) $pdo->query("SELECT r.id FROM resources r JOIN resource_categories c ON c.id = r.category_id
    WHERE c.code = 'pitch' AND r.is_active = 1 AND r.is_booking_pitch = 0 LIMIT 1")->fetchColumn();
$firstKey = SpielplusImport::teamKey('Heim', 'E-Junioren');
$secondKey = SpielplusImport::teamKey('Andere', 'Herren');
$importer->saveMapping($rows, $firstKey, [$pitchId], '30', '80', $teamId);
$importer->saveMapping($rows, $secondKey, [$pitchId], '20', '100', $teamId);
$importer->import($rows, [$firstKey => [$pitchId]], ['id' => $recipient['id'], 'role' => 'manager'], ['0']);
$pdo->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)')
    ->execute(['sp_name_legacy', 'Alter Name']);
$pdo->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)')
    ->execute(['sp_team_legacy_1', $pitchId]);
$pdo->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)')
    ->execute(['spXpair_unrelated', 'unrelated']);
$before = [
    'bookings' => (int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn(),
    'keys' => (int) $pdo->query('SELECT COUNT(*) FROM spielplus_import_keys')->fetchColumn(),
    'teams' => (int) $pdo->query('SELECT COUNT(*) FROM teams')->fetchColumn(),
];
$application = new Application($config, $pdo);
$_SESSION['user_id'] = $recipient['id'];
$_SESSION['_auth_password_hash'] = 'test-hash';
$_SESSION['csrf_token'] = 'test-token';
$_POST = ['_csrf' => 'test-token'];
try {
    (new ReflectionMethod(Application::class, 'handleAction'))->invoke($application, 'spielplus-mappings-clear');
    throw new LogicException('A manager was allowed to reset import settings.');
} catch (RuntimeException $exception) {
    checkSettings(str_contains($exception->getMessage(), 'Rechte'), 'Only admins may reset import settings.');
}
$_SESSION['user_id'] = $adminId;
$_POST['_csrf'] = 'wrong-token';
try {
    (new ReflectionMethod(Application::class, 'handleAction'))->invoke($application, 'spielplus-mappings-clear');
    throw new LogicException('The reset accepted an invalid CSRF token.');
} catch (RuntimeException $exception) {
    checkSettings(str_contains($exception->getMessage(), 'Sitzung'), 'The reset must validate its CSRF token.');
}
checkSettings($importer->mappings($rows)[$firstKey]['team_id'] === $teamId,
    'Rejected reset attempts must not change the mappings.');
$process = proc_open([PHP_BINARY, __FILE__, '--clear-spielplus-mappings', (string) $adminId], [
    0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
], $pipes);
checkSettings(is_resource($process), 'The reset action process must start.');
fclose($pipes[0]);
$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
checkSettings(proc_close($process) === 0, 'The admin reset action failed: ' . $output);
$resetMappings = $importer->mappings($rows);
checkSettings($resetMappings[$firstKey]['team_id'] === '' && $resetMappings[$firstKey]['ids'] === []
    && $resetMappings[$firstKey]['warmup'] === 45 && $resetMappings[$firstKey]['duration'] === 70
    && $resetMappings[$secondKey]['team_id'] === '' && $resetMappings[$secondKey]['ids'] === []
    && $resetMappings[$secondKey]['warmup'] === 45 && $resetMappings[$secondKey]['duration'] === 110,
    'The reset must remove every team mapping and restore the configured time defaults.');
checkSettings((int) $pdo->query("SELECT COUNT(*) FROM app_settings WHERE LEFT(setting_key, 8)
    IN ('sp_pair_', 'sp_name_', 'sp_team_')")->fetchColumn() === 0
    && $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'spXpair_unrelated'")->fetchColumn() === 'unrelated'
    && $settings->get('booking') === $booking,
    'Legacy mappings must be removed without touching unrelated settings.');
checkSettings((int) $pdo->query('SELECT COUNT(*) FROM booking_occurrences')->fetchColumn() === $before['bookings']
    && (int) $pdo->query('SELECT COUNT(*) FROM spielplus_import_keys')->fetchColumn() === $before['keys']
    && (int) $pdo->query('SELECT COUNT(*) FROM teams')->fetchColumn() === $before['teams'],
    'The reset must preserve imported bookings, import keys and teams.');
$importer->clearMappings();
unset($_SESSION['user_id'], $_SESSION['_auth_password_hash'], $_SESSION['csrf_token']);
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
$settings->save('notifications', ['digest_time' => '16:00, 09:00,16:00', 'urgency_hours' => 24, 'retention_days' => 180]);
checkSettings($settings->get('notifications')['digest_time'] === '09:00, 16:00',
    'Digest times must be sorted and duplicates removed.');
$service = new BookingNotificationService($pdo, $mailer, $config);
$service->notify($recipient, 'Mehrere Uhrzeiten', 'Mehrere Uhrzeiten', 'pitch', 'Test', $future);
$nextDigest = $pdo->query('SELECT digest_at FROM booking_notifications WHERE id = ' . (int) $pdo->lastInsertId())->fetchColumn();
$now = new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
$expected = $now->setTime(9, 0);
if ($expected <= $now) {
    $expected = $now->setTime(16, 0);
    if ($expected <= $now) {
        $expected = $now->modify('+1 day')->setTime(9, 0);
    }
}
checkSettings($nextDigest === $expected->format('Y-m-d H:i:s'), 'The next configured digest time must be used.');
$settings->save('notifications', ['digest_time' => '02:30, 03:00', 'urgency_hours' => 24, 'retention_days' => 180]);
$dstService = new BookingNotificationService($pdo, $mailer, $config);
$nextSlot = new ReflectionMethod(BookingNotificationService::class, 'nextDigestAt');
$latestSlot = new ReflectionMethod(BookingNotificationService::class, 'latestDigestAt');
checkSettings($nextSlot->invoke($dstService, new DateTimeImmutable('2027-03-28 01:59:00', new DateTimeZone('Europe/Berlin')))
        ->format('H:i') === '03:00'
    && $latestSlot->invoke($dstService, new DateTimeImmutable('2027-03-28 03:45:00', new DateTimeZone('Europe/Berlin')))
        ->format('H:i') === '03:30',
    'Digest slots must remain chronologically ordered when daylight saving time skips an hour.');
$pastCount = (int) $pdo->query('SELECT COUNT(*) FROM booking_notifications')->fetchColumn();
$service->notify($recipient, 'Vergangen', 'Vergangen', 'pitch', 'Test', $now->modify('-1 minute')->format('Y-m-d H:i:s'));
checkSettings((int) $pdo->query('SELECT COUNT(*) FROM booking_notifications')->fetchColumn() === $pastCount,
    'Notifications for started events must not be queued.');
$service->notify($recipient, 'Abgelaufen', 'Abgelaufen', 'pitch', 'Test', $now->modify('+1 hour')->format('Y-m-d H:i:s'));
$expiredId = (int) $pdo->lastInsertId();
$pdo->prepare('UPDATE booking_notifications SET impact_at = ? WHERE id = ?')
    ->execute([$now->modify('-1 minute')->format('Y-m-d H:i:s'), $expiredId]);
$service->processScheduled();
checkSettings($pdo->query("SELECT status FROM booking_notifications WHERE id = $expiredId")->fetchColumn() === 'cancelled'
    && $mailer->messages === [], 'Queued notifications must not be sent after an event starts.');
$settings->save('notifications', ['digest_time' => '09:35', 'urgency_hours' => 24, 'retention_days' => 180]);
$service = new BookingNotificationService($pdo, $mailer, $config);
$urgent = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->modify('+25 hours')->format('Y-m-d H:i:s');
$service->notify($recipient, 'Nicht dringend', 'Nicht dringend', 'pitch', 'Test', $urgent);
checkSettings($mailer->messages === [], 'Configured urgency must prevent premature immediate mail.');
checkSettings(str_contains(Views::functionalSettings('calendar', $settings->get('calendar'), 'csrf'), 'name="view"'),
    'Settings form missing.');
echo "Functional settings checks passed.\n";
