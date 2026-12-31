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
use App\Security;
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
if (($argv[1] ?? '') === '--settings-route') {
    $request = json_decode((string) getenv('SETTINGS_ROUTE'), true, 512, JSON_THROW_ON_ERROR);
    Security::startSession();
    $_SESSION['user_id'] = $request['user_id'];
    $_SESSION['_auth_password_hash'] = 'test-hash';
    $_SERVER['REQUEST_METHOD'] = $request['method'];
    $_GET = $request['method'] === 'POST'
        ? ['action' => 'functional-settings-save']
        : ($request['group'] === 'system'
            ? ['page' => 'system-settings']
            : ['page' => 'functional-settings', 'group' => $request['group']]);
    $_POST = $request['data'] + ['_csrf' => Security::csrfToken()];
    ob_start();
    register_shutdown_function(static function (): void {
        echo json_encode(['html' => (string) ob_get_clean(), 'status' => http_response_code(),
            'flash' => $_SESSION['_flash'] ?? null], JSON_THROW_ON_ERROR);
        session_destroy();
    });
    (new Application($config, $pdo))->run();
    exit;
}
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
$spielplusDocument = new DOMDocument();
$spielplusDocument->loadHTML('<?xml encoding="UTF-8">'
    . Views::functionalSettings('spielplus', $booking, 'csrf'), LIBXML_NOERROR | LIBXML_NOWARNING);
$spielplusXPath = new DOMXPath($spielplusDocument);
foreach ([
    [$xpath, 'Buchungsdauern', ['duration_default', 'duration_match', 'duration_turnier', 'duration_bus', 'game_offset', 'durations[external]']],
    [$spielplusXPath, 'SpielPlus-verantwortliche Person', ['spielplus_contact_name', 'spielplus_contact_email']],
    [$spielplusXPath, 'SpielPlus', ['import_young', 'import_other', 'import_warmup']],
] as [$pageXPath, $legend, $names]) {
    foreach ($names as $name) {
        checkSettings($pageXPath->query('//fieldset[legend="' . $legend . '"]//*[@name="' . $name . '"]'
            . '/ancestor::div[contains(concat(" ", normalize-space(@class), " "), " col-12 ")'
            . ' and not(contains(concat(" ", normalize-space(@class), " "), " col-md-6 "))]')->length === 1,
            "Setting $name must appear in a full-width $legend row.");
    }
}
checkSettings($xpath->query('//*[@name="import_young" or @name="spielplus_contact_name"]')->length === 0
    && $spielplusXPath->query('//*[@name="duration_default" or @name="durations[external]"]')->length === 0,
    'Each settings page must show only its own fields.');
checkSettings($spielplusXPath->query('//fieldset[legend="SpielPlus-verantwortliche Person"]'
    . '/following-sibling::fieldset[1][legend="SpielPlus"]')->length === 1,
    'The SpielPlus contact section must precede the import settings.');
checkSettings($xpath->query('//input[@name="durations[external]"][@value="105"]')->length === 1
    && $xpath->query('//*[@name="time_step"]')->length === 0,
    'Grouping must preserve custom durations without exposing a configurable time step.');
checkSettings($spielplusXPath->query('//input[@name="spielplus_contact_name"][@type="text"]')->length === 1
    && $spielplusXPath->query('//input[@name="spielplus_contact_email"][@type="email"]')->length === 1,
    'The SpielPlus contact must have name and email fields.');
checkSettings($spielplusXPath->query('//form[@action="/?action=spielplus-mappings-clear"][@method="post"]'
    . '[@data-confirm-action="spielplus-reset"]/input[@name="_csrf"][@value="csrf"]')->length === 1,
    'The SpielPlus settings must provide a separate CSRF-protected confirmation form.');
checkSettings($xpath->query('//form[@action="/?action=spielplus-mappings-clear"]')->length === 0
    && !str_contains(Views::functionalSettings('calendar', $settings->get('calendar'), 'csrf'), 'spielplus-mappings-clear'),
    'The reset action must only appear in SpielPlus settings.');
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
$contactHtml = Views::functionalSettings('spielplus', $settings->get('booking'), 'csrf');
checkSettings(str_contains($contactHtml, 'value="Anna &lt;Beispiel&gt;"')
    && str_contains($contactHtml, 'value="anna@example.test"'),
    'The SpielPlus contact must be displayed with escaped values.');
$bookingInput = array_intersect_key($booking, array_flip([
    'duration_default', 'duration_match', 'duration_turnier', 'duration_bus', 'game_offset',
]));
$spielplusInput = array_intersect_key($booking, array_flip([
    'import_young', 'import_other', 'import_warmup', 'spielplus_contact_name', 'spielplus_contact_email',
]));
$settings->saveBookingSection('spielplus', array_replace($spielplusInput, [
    'import_young' => 75, 'duration_default' => 999, 'durations' => ['external' => '777'],
]));
checkSettings($settings->get('booking')['import_young'] === 75
    && $settings->get('booking')['duration_default'] === $booking['duration_default']
    && !isset($settings->bookingDurations()['external']), 'SpielPlus saves must not modify booking settings.');
$settings->saveBookingSection('booking', array_replace($bookingInput, [
    'duration_default' => 95, 'import_young' => 10, 'durations' => ['external' => '105'],
]));
checkSettings($settings->get('booking')['duration_default'] === 95
    && $settings->get('booking')['import_young'] === 75
    && $settings->get('booking')['spielplus_contact_email'] === 'anna@example.test'
    && $settings->bookingDurations()['external'] === 105, 'Booking saves must preserve all SpielPlus settings.');
try {
    $settings->saveBookingSection('spielplus', ['import_young' => 100]);
    throw new LogicException('Incomplete settings were accepted.');
} catch (RuntimeException $exception) {
    checkSettings($settings->get('booking')['import_young'] === 75, 'Incomplete input must not change settings.');
}
$settings->save('booking', $booking + ['durations' => ['external' => '']]);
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
$route = static function (string $method, string $group, int $userId, array $data = []): array {
    $process = proc_open([PHP_BINARY, __FILE__, '--settings-route'], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, null, array_merge(getenv(), ['SETTINGS_ROUTE' => json_encode([
        'method' => $method, 'group' => $group, 'user_id' => $userId, 'data' => $data,
    ], JSON_THROW_ON_ERROR)]));
    checkSettings(is_resource($process), 'Could not start the settings route test.');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    checkSettings(proc_close($process) === 0, 'Settings route failed: ' . $error);
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
};
foreach (['booking', 'spielplus', 'notifications', 'calendar', 'system'] as $group) {
    $page = $route('GET', $group, $adminId);
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $page['html'], LIBXML_NOERROR | LIBXML_NOWARNING);
    $pageXPath = new DOMXPath($document);
    $url = $group === 'system' ? '/?page=system-settings' : '/?page=functional-settings&group=' . $group;
    checkSettings($pageXPath->query('//nav[@aria-label="Einstellungsbereiche"]/a')->length === 5
        && $pageXPath->query('//nav[@aria-label="Einstellungsbereiche"]/a[@aria-current="page"][@href="' . $url . '"]')->length === 1,
        'Each settings area must show all navigation links and identify the current area.');
    checkSettings($group === 'system'
        ? str_contains($page['html'], 'action=system-settings-save')
        : str_contains($page['html'], 'name="group" value="' . $group . '"'),
        'Admins must be able to open each settings area.');
    checkSettings($route('GET', $group, $recipient['id'])['status'] === 403,
        'Managers must not access the settings pages.');
}
$result = $route('POST', 'spielplus', $adminId, array_replace($spielplusInput, [
    'group' => 'spielplus', 'import_young' => '80', 'duration_default' => '999',
]));
checkSettings(($result['flash']['type'] ?? '') === 'info' && $settings->get('booking')['import_young'] === 80
    && $settings->get('booking')['duration_default'] === $booking['duration_default'],
    'Saving SpielPlus through the route must preserve booking values.');
$result = $route('POST', 'booking', $adminId, array_replace($bookingInput, [
    'group' => 'booking', 'duration_default' => '96', 'import_young' => '10',
]));
checkSettings(($result['flash']['type'] ?? '') === 'info' && $settings->get('booking')['duration_default'] === 96
    && $settings->get('booking')['import_young'] === 80,
    'Saving booking settings through the route must preserve SpielPlus values.');
$result = $route('POST', 'spielplus', $recipient['id'], $spielplusInput + ['group' => 'spielplus']);
checkSettings(($result['flash']['type'] ?? '') === 'danger' && $settings->get('booking')['import_young'] === 80,
    'Managers must not save settings.');
$settings->save('booking', $booking);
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
