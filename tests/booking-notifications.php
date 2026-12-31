<?php
declare(strict_types=1);

use App\BookingNotificationService;
use App\BookingService;
use App\Application;
use App\Config;
use App\Database;
use App\DatabaseSetup;
use App\MailSender;
use App\Mailer;
use App\PushService;
use App\UserService;
use App\Views;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;

require getcwd() . '/www/vendor/autoload.php';

$config = Config::fromEnvironment('/dev/null', '/dev/null');
if (!preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME'))) {
    throw new RuntimeException('Run this test only against a dedicated test database.');
}

final class FakeNotificationMailer implements MailSender
{
    public array $messages = [];
    public bool $failNext = false;

    public function send(string $recipient, string $subject, string $html, string $text): void
    {
        if ($this->failNext) {
            $this->failNext = false;
            throw new RuntimeException('Simulated mail failure.');
        }
        $this->messages[] = compact('recipient', 'subject', 'html', 'text');
    }
}

$pdo = Database::connect($config);
$setup = new DatabaseSetup($pdo);
$setup->initialize(false);
$pdo->exec("INSERT INTO users (username, name, role, status) VALUES ('legacy-push-test', 'Legacy Device', 'trainer', 'active')");
$legacyUserId = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, public_key, auth_token, content_encoding)
     VALUES (?, 'https://example.test/legacy', ?, 'key', 'auth', 'aes128gcm')"
)->execute([$legacyUserId, hash('sha256', 'https://example.test/legacy', true)]);
$pdo->exec('ALTER TABLE push_subscriptions DROP COLUMN device_label, DROP COLUMN registered_at');
$pdo->exec("DELETE FROM schema_migrations WHERE migration = '20261227_03_push_device_metadata.php'");
$setup->migrate();
$legacyDevices = (new PushService($pdo, $config))->devices($legacyUserId);
if (count($legacyDevices) !== 1 || $legacyDevices[0]['label'] !== 'Unbekanntes Gerät / Browser'
    || $legacyDevices[0]['registered_at'] !== null) {
    throw new RuntimeException('Migrating push devices must preserve existing subscriptions without inventing metadata.');
}
$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$legacyUserId]);
$suffix = bin2hex(random_bytes(5));
$insertUser = $pdo->prepare(
    "INSERT INTO users (email, username, name, role, status)
     VALUES (:email, :username, :name, 'manager', 'active')"
);
$insertUser->execute([
    'email' => "notifications-{$suffix}@example.test",
    'username' => "notification-{$suffix}",
    'name' => 'Notification Tester',
]);
$recipient = [
    'id' => (int) $pdo->lastInsertId(),
    'email' => "notifications-{$suffix}@example.test",
    'name' => 'Notification Tester',
];
$pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
    ->execute([password_hash('Test password 1234!', PASSWORD_DEFAULT), $recipient['id']]);
$mailer = new FakeNotificationMailer();
$service = new BookingNotificationService($pdo, $mailer, $config);
$vapid = VAPID::createVapidKeys();
$pushConfig = $config->withOverrides([
    'WEB_PUSH_PUBLIC_KEY' => $vapid['publicKey'],
    'WEB_PUSH_PRIVATE_KEY' => $vapid['privateKey'],
    'WEB_PUSH_SUBJECT' => 'mailto:admin@example.test',
]);
$push = new PushService($pdo, $pushConfig);
$_SESSION = [
    'user_id' => $recipient['id'],
    '_auth_password_hash' => $pdo->query('SELECT password_hash FROM users WHERE id = ' . $recipient['id'])->fetchColumn(),
];
$_SERVER['REQUEST_METHOD'] = 'GET';
$application = new Application($pushConfig, $pdo);
$api = new ReflectionMethod(Application::class, 'handleApi');
$readPendingMailCount = static function () use ($api, $application): int {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    ob_start();
    try {
        $api->invoke($application, 'mail-count');
        $response = ob_get_clean();
    } catch (Throwable $exception) {
        ob_end_clean();
        throw $exception;
    }
    $data = json_decode((string) $response, true, 8, JSON_THROW_ON_ERROR);
    return (int) ($data['pending_mail_count'] ?? -1);
};
try {
    $api->invoke($application, 'push-key');
    throw new LogicException('A non-beta user must not obtain the push key through the API.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Beta-Benutzer')) {
        throw $exception;
    }
}
try {
    $api->invoke($application, 'push-devices');
    throw new LogicException('A non-beta user must not list push devices.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Beta-Benutzer')) {
        throw $exception;
    }
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['_csrf' => $_SESSION['csrf_token'], 'subscription' => '{}'];
try {
    $api->invoke($application, 'push-subscribe');
    throw new LogicException('A non-beta user must not subscribe through the API.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Beta-Benutzer')) {
        throw $exception;
    }
}
try {
    $api->invoke($application, 'push-status');
    throw new LogicException('A non-beta user must not query push status.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Beta-Benutzer')) {
        throw $exception;
    }
}
try {
    $api->invoke($application, 'push-device-remove');
    throw new LogicException('A non-beta user must not remove push devices.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Beta-Benutzer')) {
        throw $exception;
    }
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
$base64url = static fn(string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
$subscription = [
    'endpoint' => 'https://fcm.googleapis.com/fcm/send/test-' . $suffix,
    'keys' => ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => $base64url(random_bytes(16))],
    'contentEncoding' => 'aes128gcm',
];
try {
    $push->subscribe($recipient['id'], $subscription);
    throw new LogicException('A non-beta user must not be able to subscribe.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Beta-Benutzer')) {
        throw $exception;
    }
}
$users = new UserService($pdo, new Mailer($config), $config);
$setBeta = static function (bool $enabled) use ($users, $recipient): void {
    $users->updateDetails(
        $recipient['id'], $recipient['email'], $recipient['name'], 'manager', 'active',
        0, '', null, null, null, $enabled
    );
};
$setBeta(true);
ob_start();
$api->invoke($application, 'push-key');
$keyResponse = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
if (($keyResponse['publicKey'] ?? null) !== $vapid['publicKey']) {
    throw new RuntimeException('An active beta user must be able to obtain the push key.');
}
$users->updateOwnPushNotifications($recipient['id'], false);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['_csrf' => $_SESSION['csrf_token'], 'subscription' => json_encode($subscription, JSON_THROW_ON_ERROR)];
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36';
ob_start();
$api->invoke($application, 'push-subscribe');
$subscribeResponse = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
if (($subscribeResponse['success'] ?? false) !== true
    || (int) $pdo->query('SELECT enabled FROM push_preferences WHERE user_id = ' . $recipient['id'])->fetchColumn() !== 1
    || (int) $pdo->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn() !== 1) {
    throw new RuntimeException('Subscribing must enable push for the account and register the device together.');
}
$_POST = ['_csrf' => $_SESSION['csrf_token'], 'endpoint' => $subscription['endpoint']];
ob_start();
$api->invoke($application, 'push-status');
$statusResponse = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
if (($statusResponse['registered'] ?? null) !== true || $push->subscriptionId(0, $subscription['endpoint']) !== null) {
    throw new RuntimeException('Push status must be scoped to the current account and device.');
}
$_POST['endpoint'] .= '-other';
ob_start();
$api->invoke($application, 'push-status');
$statusResponse = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
if (($statusResponse['registered'] ?? null) !== false) {
    throw new RuntimeException('An unknown push device must be reported as unregistered.');
}
$deviceId = (int) $push->subscriptionId($recipient['id'], $subscription['endpoint']);
$deviceList = $push->devices($recipient['id']);
if (count($deviceList) !== 1 || $deviceList[0]['id'] !== $deviceId
    || $deviceList[0]['label'] !== 'Chrome · Android' || $deviceList[0]['registered_at'] === null
    || array_key_exists('endpoint', $deviceList[0])) {
    throw new RuntimeException('Device management must show browser metadata without exposing the endpoint.');
}
try {
    $push->removeDevice(0, $deviceId);
    throw new LogicException('A user must not be able to remove another user’s device.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'nicht gefunden')) {
        throw $exception;
    }
}
if ($push->subscriptionId($recipient['id'], $subscription['endpoint']) !== $deviceId) {
    throw new RuntimeException('Another user must not be able to remove this device.');
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
$users->updateOwnPushNotifications($recipient['id'], false);
$push->subscribe($recipient['id'], $subscription);
if ((int) $pdo->query('SELECT enabled FROM push_preferences WHERE user_id = ' . $recipient['id'])->fetchColumn() !== 1
    || (int) $pdo->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn() !== 1) {
    throw new RuntimeException('Activating an existing device must re-enable push without duplicating it.');
}
$pdo->prepare('UPDATE users SET booking_notifications_enabled = 0 WHERE id = ?')->execute([$recipient['id']]);
$service->notify($recipient, 'Push only', 'Neue Buchungsanfrage', 'pitch', 'Text',
    (new DateTimeImmutable('+2 days'))->format('Y-m-d H:i:s'), 123, true);
if ((int) $pdo->query('SELECT COUNT(*) FROM push_deliveries')->fetchColumn() !== 1
    || (int) $pdo->query('SELECT COUNT(*) FROM booking_notifications')->fetchColumn() !== 0) {
    throw new RuntimeException('Push must be queued independently of disabled email.');
}
$setBeta(false);
if ((int) $pdo->query('SELECT COUNT(*) FROM push_deliveries')->fetchColumn() !== 0) {
    throw new RuntimeException('Removing beta access must discard pending push deliveries.');
}
$service->notify($recipient, 'Not beta', 'Neue Buchungsanfrage', 'pitch', 'Text',
    (new DateTimeImmutable('+2 days'))->format('Y-m-d H:i:s'), 123, true);
if ((int) $pdo->query('SELECT COUNT(*) FROM push_deliveries')->fetchColumn() !== 0) {
    throw new RuntimeException('A non-beta user must not receive new push deliveries.');
}
$pdo->exec(
    "INSERT INTO push_deliveries (subscription_id, heading, expires_at, next_attempt_at)
     SELECT id, 'Stale', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP() FROM push_subscriptions"
);
if ($push->process() !== [] || (int) $pdo->query('SELECT COUNT(*) FROM push_deliveries')->fetchColumn() !== 1) {
    throw new RuntimeException('The scheduler must not deliver stale non-beta notifications.');
}
$pdo->exec('DELETE FROM push_deliveries');
$setBeta(true);
$service->notify($recipient, 'Push only', 'Neue Buchungsanfrage', 'pitch', BookingNotificationService::noticeBody('Text', [
    ['Kategorie', 'Training / E1'],
    ['Datum / Uhrzeit', "04.01.2027, 18:00 – 19:30 Uhr\n(erster Termin)"],
    ['Ressource', 'Platz 2'],
    ['Interne Notiz', 'geheim'],
    ['Angefragt von', 'Person'],
]), (new DateTimeImmutable('+2 days'))->format('Y-m-d H:i:s'), 123, true);
$queuedPush = $pdo->query('SELECT heading FROM push_deliveries')->fetchColumn();
if ($queuedPush !== "Neue Buchungsanfrage\nTraining / E1\n04.01.2027, 18:00 – 19:30 Uhr (erster Termin)\nPlatz 2") {
    throw new RuntimeException('Push must name the appointment without notes or requester: ' . $queuedPush);
}
$push->subscribe($recipient['id'], $subscription);
if ((int) $pdo->query('SELECT COUNT(*) FROM push_deliveries')->fetchColumn() !== 1) {
    throw new RuntimeException('Refreshing a device must retain its pending notifications.');
}
$service->cancelPendingActionNotifications(123, 'booking');
if ((int) $pdo->query('SELECT COUNT(*) FROM push_deliveries')->fetchColumn() !== 0) {
    throw new RuntimeException('Closed requests must not send stale push notifications.');
}
$service->notify(['id' => $recipient['id'], 'email' => '', 'name' => $recipient['name']],
    'No email', 'Neue Buchungsanfrage', 'pitch', 'Text',
    (new DateTimeImmutable('+2 days'))->format('Y-m-d H:i:s'), 123, true);
if ((int) $pdo->query('SELECT COUNT(*) FROM push_deliveries')->fetchColumn() !== 1) {
    throw new RuntimeException('A user without email must still receive push notifications.');
}
$service->cancelPendingActionNotifications(123, 'booking');
$service->notify($recipient, 'Disable pending', 'Termin geändert', 'pitch', 'Text',
    (new DateTimeImmutable('+2 days'))->format('Y-m-d H:i:s'));
$users->updateOwnPushNotifications($recipient['id'], false);
if ((int) $pdo->query('SELECT COUNT(*) FROM push_deliveries')->fetchColumn() !== 0) {
    throw new RuntimeException('Disabling push in the push settings must remove pending deliveries.');
}
$service->notify($recipient, 'Disabled push', 'Termin geändert', 'pitch', 'Text',
    (new DateTimeImmutable('+2 days'))->format('Y-m-d H:i:s'));
if ((int) $pdo->query('SELECT COUNT(*) FROM push_deliveries')->fetchColumn() !== 0) {
    throw new RuntimeException('Disabled push must not queue a notification.');
}
$badSubscription = $subscription;
$badSubscription['endpoint'] = 'https://127.0.0.1/private';
try {
    $push->subscribe($recipient['id'], $badSubscription);
    throw new RuntimeException('An internal push endpoint must be rejected.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() === 'An internal push endpoint must be rejected.') {
        throw $exception;
    }
}
if ((int) $pdo->query('SELECT enabled FROM push_preferences WHERE user_id = ' . $recipient['id'])->fetchColumn() !== 0) {
    throw new RuntimeException('A failed subscription must not enable push for the account.');
}
$push->unsubscribe($recipient['id'], $subscription['endpoint']);
$pdo->prepare('DELETE FROM push_preferences WHERE user_id = ?')->execute([$recipient['id']]);
$pdo->prepare('UPDATE users SET booking_notifications_enabled = 1 WHERE id = ?')->execute([$recipient['id']]);
$endpoints = [];
foreach (range(1, 3) as $number) {
    $device = $subscription;
    $device['endpoint'] .= '-' . $number;
    $endpoints[] = $device['endpoint'];
    $push->subscribe($recipient['id'], $device);
}
$push->enqueue($recipient['id'], 'Termin geändert', gmdate('Y-m-d H:i:s', time() + 7200), null, false);
$mock = new MockHandler([new Response(201), new Response(503), new Response(410)]);
$client = new WebPush(['VAPID' => $vapid + ['subject' => 'mailto:admin@example.test']], [], 10, ['handler' => $mock]);
$sent = [];
$recordSent = static function (int $userId, string $username) use (&$sent): void {
    $sent[] = [$userId, $username];
};
$errors = (new PushService($pdo, $pushConfig, $client))->process($recordSent);
if (count($errors) !== 1 || (int) $pdo->query('SELECT COUNT(*) FROM push_deliveries')->fetchColumn() !== 1
    || (int) $pdo->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn() !== 2
    || (int) $pdo->query('SELECT attempts FROM push_deliveries')->fetchColumn() !== 1
    || $sent !== [[$recipient['id'], "notification-{$suffix}"]]) {
    throw new RuntimeException('Push must retry failures, remove expired subscriptions and retain successful deliveries only once: '
        . json_encode(['errors' => $errors, 'deliveries' => $pdo->query('SELECT attempts FROM push_deliveries')->fetchAll(),
            'subscriptions' => $pdo->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn()], JSON_THROW_ON_ERROR));
}
$pdo->exec('UPDATE push_deliveries SET next_attempt_at = UTC_TIMESTAMP()');
$client = new WebPush(['VAPID' => $vapid + ['subject' => 'mailto:admin@example.test']], [], 10,
    ['handler' => new MockHandler([new Response(201)])]);
if ((new PushService($pdo, $pushConfig, $client))->process($recordSent) !== []
    || (int) $pdo->query('SELECT COUNT(*) FROM push_deliveries')->fetchColumn() !== 0
    || $sent !== [[$recipient['id'], "notification-{$suffix}"], [$recipient['id'], "notification-{$suffix}"]]) {
    throw new RuntimeException('A successful push retry must clear the pending delivery.');
}
if ((int) $pdo->query('SELECT COUNT(*) FROM booking_access_tokens WHERE user_id = ' . $recipient['id'])->fetchColumn() < 2) {
    throw new RuntimeException('Push links must carry a login token for their recipient.');
}
$push->enqueue($recipient['id'], 'Termin geändert', gmdate('Y-m-d H:i:s', time() + 7200), null, false);
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
$api->invoke($application, 'push-devices');
$deviceResponse = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
if (count($deviceResponse['devices'] ?? []) !== 2) {
    throw new RuntimeException('The device list API must show all registered devices.');
}
$removedId = $deviceResponse['devices'][0]['id'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['_csrf' => $_SESSION['csrf_token'], 'id' => $removedId];
ob_start();
$api->invoke($application, 'push-device-remove');
$removeResponse = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
if (($removeResponse['success'] ?? false) !== true || count($push->devices($recipient['id'])) !== 1
    || (int) $pdo->query('SELECT COUNT(*) FROM push_deliveries')->fetchColumn() !== 1) {
    throw new RuntimeException('Removing one device must discard only its queued notifications.');
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
foreach ($endpoints as $endpoint) {
    $push->unsubscribe($recipient['id'], $endpoint);
}
$zone = new DateTimeZone('Europe/Berlin');
$future = static fn(int $hours): string => (new DateTimeImmutable('now', $zone))
    ->modify(($hours >= 0 ? '+' : '') . $hours . ' hours')
    ->format('Y-m-d H:i:s');
$mailCountBefore = $readPendingMailCount();
$mailCountSuffix = bin2hex(random_bytes(5));
$insertMailCountRecipient = $pdo->prepare(
    "INSERT INTO users (email, username, name, role, status)
     VALUES (?, ?, 'Mail Count Tester', 'trainer', 'active')"
);
$insertMailCountRecipient->execute([
    "mail-count-{$mailCountSuffix}@example.test",
    "mail-count-{$mailCountSuffix}",
]);
$mailCountRecipient = [
    'id' => (int) $pdo->lastInsertId(),
    'email' => "mail-count-{$mailCountSuffix}@example.test",
    'name' => 'Mail Count Tester',
];
$service->notify(
    $mailCountRecipient, 'Queue status', 'Buchung geändert', 'pitch', 'Aktueller Termin',
    $future(72)
);
$pdo->prepare(
    "UPDATE booking_notifications SET force_delivery = 1, next_attempt_at = ?
     WHERE recipient_id = ? AND status = 'pending'"
)->execute([$future(-60), $mailCountRecipient['id']]);
if ($readPendingMailCount() !== $mailCountBefore + 1) {
    throw new RuntimeException('The live mail counter must include newly queued trainer mail.');
}
$service->processScheduled();
if ($readPendingMailCount() !== $mailCountBefore) {
    throw new RuntimeException('The live mail counter must reflect mail sent by the scheduler.');
}
$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$mailCountRecipient['id']]);
$mailer->messages = [];
$legacyIds = [];
foreach ([
    ['Neue Änderungsanfrage', true, 'pending'],
    ['Änderungsanfrage geändert', true, 'sending'],
    ['Neue Stornierungsanfrage', true, 'pending'],
    ['Neue Buchungsanfrage', true, 'pending'],
    ['Neue Änderungsanfrage', false, 'pending'],
    ['Neue Änderungsanfrage', true, 'sent'],
] as [$heading, $requiresAction, $status]) {
    $service->notify($recipient, $heading, $heading, 'pitch', 'Alte Nachricht', $future(72), null, $requiresAction);
    $legacyIds[] = (int) $pdo->lastInsertId();
    $pdo->prepare('UPDATE booking_notifications SET status = ? WHERE id = ?')->execute([$status, end($legacyIds)]);
}
$setup->applyLegacySchemaMigration();
$legacyStatus = $pdo->prepare('SELECT status FROM booking_notifications WHERE id = ?');
foreach ($legacyIds as $index => $legacyId) {
    $legacyStatus->execute([$legacyId]);
    $expected = $index < 3 ? 'cancelled' : ($index === 5 ? 'sent' : 'pending');
    if ($legacyStatus->fetchColumn() !== $expected) {
        throw new RuntimeException('Only unsent unlinked legacy change requests must be discarded during migration.');
    }
}
$pdo->prepare("UPDATE booking_notifications SET status = 'cancelled' WHERE id IN (?, ?, ?) AND status = 'pending'")
    ->execute(array_slice($legacyIds, 3));
$notify = static fn(string $subject, string $impactAt): array => $service->notify(
    $recipient,
    $subject,
    $subject,
    'pitch',
    "Mannschaft: Test\nUhrzeit wurde geändert.",
    $impactAt
);
$sendNow = static fn(): array => $service->sendNow();

$errors = $notify('Kurzfristiger Termin', $future(47));
if ($errors !== [] || count($mailer->messages) !== 0) {
    throw new RuntimeException('Urgent notifications must be queued until the scheduler runs.');
}
$queuedOverview = $service->queuedMailOverview();
if (count($queuedOverview) !== 1 || $queuedOverview[0]['subject'] !== 'Kurzfristiger Termin'
    || $queuedOverview[0]['status'] !== 'Vorgemerkt' || $service->deliveryHistory()['items'] !== []) {
    throw new RuntimeException('The overview must show queued messages separately from sent mail.');
}
$service->processScheduled();
if (count($mailer->messages) !== 1) {
    throw new RuntimeException('The scheduler must deliver urgent notifications.');
}
$history = $service->deliveryHistory();
if (count($history['items']) !== 1 || $history['items'][0]['subject'] !== 'Kurzfristiger Termin'
    || !str_contains($history['items'][0]['body'], 'Uhrzeit wurde geändert.')
    || $service->queuedMailOverview() !== []) {
    throw new RuntimeException('A successful delivery must appear once in the sent-mail history.');
}
$overviewHtml = Views::bookingMails([[
    'recipient_name' => '<Trainer>', 'recipient_email' => 'trainer@example.test',
    'subject' => '<Test>', 'status' => 'Vorgemerkt', 'scheduled_at' => '01.01.2030, 10:00',
    'body' => '<script>alert(1)</script>',
]], $history, 1, 2, 'csrf', [[
    'recipient_name' => 'SpielPlus', 'recipient_email' => 'games@example.test',
    'subject' => 'SpielPlus: Spiel zur Anlage', 'status' => 'Vorgemerkt',
    'scheduled_at' => '', 'body' => "Spielmeldung\n\nMeldung: Spiel anlegen\nMannschaft: U17",
    'source' => 'SpielPlus',
]], [
    'items' => [[
        'recipient_name' => 'SpielPlus', 'recipient_email' => 'games@example.test',
        'subject' => 'SpielPlus: Spiel zur Anlage', 'body' => 'Gesendete Spielmeldung',
        'sent_at' => '2026-01-01 12:00:00', 'source' => 'SpielPlus',
    ]],
    'page' => 1,
    'page_count' => 1,
]);
if (!str_contains($overviewHtml, '&lt;Trainer&gt;') || !str_contains($overviewHtml, '&lt;script&gt;')
    || str_contains($overviewHtml, '<script>')
    || !str_contains($overviewHtml, '<h1 class="h3 mb-0">Mailversand</h1>')
    || !str_contains($overviewHtml, 'data-mail-send-button')
    || !str_contains($overviewHtml, 'data-pending-mail-count>2</span>')
    || !str_contains($overviewHtml, '<h2 class="h5">Alle Mails</h2>')
    || substr_count($overviewHtml, '<table') !== 1
    || !str_contains($overviewHtml, 'aria-label="Versendet"')
    || !str_contains($overviewHtml, 'Spielmeldung')
    || !str_contains($overviewHtml, 'mail-overview-preview')
    || !str_contains($overviewHtml, 'class="mail-overview-content-row"')
    || !str_contains($overviewHtml, '<td colspan="6">')
    || !str_contains($overviewHtml, '<dt>Meldung</dt><dd>Spiel anlegen</dd>')
    || !str_contains($overviewHtml, 'Gesendete Spielmeldung')) {
    throw new RuntimeException('Mail overview must combine all sources in one escaped table with delivery status.');
}
$queuedPageItems = array_map(static fn(int $number): array => [
    'recipient_name' => 'Tester', 'recipient_email' => 'tester@example.test',
    'subject' => "Queued {$number}", 'status' => 'Vorgemerkt', 'scheduled_at' => '',
    'body' => 'Test',
], range(1, 26));
$historyPageItems = array_map(static fn(int $number): array => [
    'recipient_name' => 'Tester', 'recipient_email' => 'tester@example.test',
    'subject' => "Sent {$number}", 'body' => 'Test',
    'sent_at' => sprintf('2026-01-01 12:%02d:00', $number),
], range(1, 26));
$pagedOverview = Views::bookingMails($queuedPageItems, [
    'items' => $historyPageItems, 'page' => 1, 'page_count' => 2, 'total' => 26,
], 2);
if (!str_contains($pagedOverview, '>Queued 26</td>') || str_contains($pagedOverview, '>Queued 1</td>')
    || !str_contains($pagedOverview, '>Sent 26</td>') || !str_contains($pagedOverview, '>Sent 25</td>')
    || str_contains($pagedOverview, '>Sent 1</td>')
    || !str_contains($pagedOverview, 'mail_page=1')
    || !str_contains($pagedOverview, 'mail_page=3')
    || !str_contains($pagedOverview, 'mail-overview-page-link')
    || !str_contains($pagedOverview, 'aria-label="Vorherige Seite"')
    || !str_contains($pagedOverview, 'aria-label="Nächste Seite"')
    || str_contains($pagedOverview, '>Zurück</a>')
    || str_contains($pagedOverview, '>Weiter</a>')) {
    throw new RuntimeException('The combined mail table must paginate across statuses and sources.');
}
$lastMailPage = Views::bookingMails($queuedPageItems, [
    'items' => $historyPageItems, 'page' => 1, 'page_count' => 2, 'total' => 26,
], 3);
if (str_contains($lastMailPage, '>Sent 3</td>')
    || !str_contains($lastMailPage, '>Sent 2</td>')
    || !str_contains($lastMailPage, '>Sent 1</td>')) {
    throw new RuntimeException('The last page of the combined mail table must include the final sent messages.');
}
$pdo->prepare(
    'INSERT INTO booking_notification_deliveries (recipient_id, recipient_name, recipient_email, subject, body, sent_at)
     VALUES (?, ?, ?, ?, ?, ?)'
)->execute([$recipient['id'], 'Old', $recipient['email'], 'Expired', 'Old message', $future(-181 * 24)]);
$service->processScheduled();
if ((int) $pdo->query("SELECT COUNT(*) FROM booking_notification_deliveries WHERE subject = 'Expired'")->fetchColumn() !== 0) {
    throw new RuntimeException('The scheduler must delete sent mail older than the configured retention period.');
}
$cancellationMailer = new FakeNotificationMailer();
$cancellationService = new BookingNotificationService($pdo, $cancellationMailer, $config);
$cancellationSuffix = bin2hex(random_bytes(5));
$insertCancellationRecipient = $pdo->prepare(
    "INSERT INTO users (email, username, name, role, status)
     VALUES (:email, :username, 'Cancellation Tester', 'trainer', 'active')"
);
$insertCancellationRecipient->execute([
    'email' => "cancellation-{$cancellationSuffix}@example.test",
    'username' => "cancellation-{$cancellationSuffix}",
]);
$cancellationRecipient = [
    'id' => (int) $pdo->lastInsertId(),
    'email' => "cancellation-{$cancellationSuffix}@example.test",
    'name' => 'Cancellation Tester',
];
$cancellationErrors = $cancellationService->notify(
    $cancellationRecipient,
    'Buchung storniert',
    'Buchung storniert',
    'pitch',
    'Die Buchung wurde storniert.',
    $future(1)
);
$cancellationService->processScheduled();
$cancellationMail = $cancellationMailer->messages[0] ?? null;
if ($cancellationErrors !== [] || $cancellationMail === null
    || str_contains($cancellationMail['html'], 'booking-access')
    || str_contains($cancellationMail['text'], 'Buchung öffnen:')) {
    throw new RuntimeException('Cancellation notifications without a live booking must not include a broken link.');
}
$pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $cancellationRecipient['id']]);
$emptyDashboard = Views::dashboard(['role' => 'manager'], [], 'csrf');
$emptyMailPage = Views::bookingMails([], [
    'items' => [], 'page' => 1, 'page_count' => 1,
], 1, $service->pendingMailCount(), 'csrf');
if ($service->pendingMailCount() !== 0 || str_contains($emptyDashboard, 'Mails versenden')
    || !str_contains($emptyMailPage, 'data-mail-send-button disabled')
    || !str_contains($emptyMailPage, 'data-pending-mail-count>0</span>')) {
    throw new RuntimeException('With no pending emails the Mailversand button must be disabled and show zero.');
}

$notify('Künftiger Termin 1', $future(72));
$notify('Künftiger Termin 2', $future(96));
$dashboard = Views::dashboard(['role' => 'manager'], [], 'csrf');
if (str_contains($dashboard, 'Mails versenden')
    || !str_contains(Views::bookingMails([], [
        'items' => [], 'page' => 1, 'page_count' => 1,
    ], 1, $service->pendingMailCount(), 'csrf'), 'data-pending-mail-count>1</span>')) {
    throw new RuntimeException('The Mailversand page must show the count; the dashboard must not show the send button.');
}
if (count($mailer->messages) !== 1 || $service->pendingMailCount() !== 1) {
    throw new RuntimeException('Notifications beyond 48 hours must wait in the digest queue.');
}
$pendingPreview = $service->manualDeliveryPreview();
$tokenCount = (int) $pdo->query('SELECT COUNT(*) FROM booking_access_tokens')->fetchColumn();
$pdo->beginTransaction();
$pdo->exec('SAVEPOINT schedule_preview');
$testNow = new DateTimeImmutable('now', $zone);
$secondsFromNow = static fn(int $seconds): DateTimeImmutable => $testNow->setTimestamp($testNow->getTimestamp() + $seconds);
$setSchedule = $pdo->prepare(
    "UPDATE booking_notifications SET impact_at = ?, digest_at = ?, next_attempt_at = ?
     WHERE recipient_id = ? AND status = 'pending'"
);
$setSchedule->execute([
    $secondsFromNow(100 * 3600)->format('Y-m-d H:i:s'),
    $secondsFromNow(3 * 3600)->format('Y-m-d H:i:s'),
    $secondsFromNow(-60)->format('Y-m-d H:i:s'), $recipient['id'],
]);
if ($service->manualDeliveryPreview()[0]['scheduled_at'] !== $secondsFromNow(3 * 3600)->format('d.m.Y, H:i')) {
    throw new RuntimeException('The preview must show the queued automatic digest time.');
}
$setSchedule->execute([
    $secondsFromNow(49 * 3600)->format('Y-m-d H:i:s'),
    $secondsFromNow(3 * 3600)->format('Y-m-d H:i:s'),
    $secondsFromNow(-60)->format('Y-m-d H:i:s'), $recipient['id'],
]);
if ($service->manualDeliveryPreview()[0]['scheduled_at'] !== $secondsFromNow(3600)->format('d.m.Y, H:i')) {
    throw new RuntimeException('The preview must account for entering the urgent 48-hour window.');
}
$setSchedule->execute([
    $secondsFromNow(100 * 3600)->format('Y-m-d H:i:s'),
    $secondsFromNow(3 * 3600)->format('Y-m-d H:i:s'),
    $secondsFromNow(4 * 3600)->format('Y-m-d H:i:s'), $recipient['id'],
]);
if ($service->manualDeliveryPreview()[0]['scheduled_at'] !== $secondsFromNow(4 * 3600)->format('d.m.Y, H:i')) {
    throw new RuntimeException('The preview must respect a delayed retry.');
}
$setSchedule->execute([
    $secondsFromNow(100 * 3600)->format('Y-m-d H:i:s'),
    $secondsFromNow(-60)->format('Y-m-d H:i:s'),
    $secondsFromNow(-60)->format('Y-m-d H:i:s'), $recipient['id'],
]);
$pdo->prepare(
    "INSERT INTO booking_notification_digest_runs (recipient_id, digest_date, status, next_attempt_at, sent_at)
     VALUES (?, ?, 'sent', ?, ?)"
)->execute([$recipient['id'], $testNow->format('Y-m-d'), $testNow->format('Y-m-d H:i:s'), $testNow->format('Y-m-d H:i:s')]);
$nextDigest = $testNow->setTime(16, 0);
if ($nextDigest <= $testNow) {
    $nextDigest = $nextDigest->modify('+1 day');
}
if ($service->manualDeliveryPreview()[0]['scheduled_at'] !== $nextDigest->format('d.m.Y, H:i')) {
    throw new RuntimeException('An already-sent digest must postpone the next automatic digest until the next slot.');
}
$pdo->exec('ROLLBACK TO SAVEPOINT schedule_preview');
$insertUser->execute([
    'email' => "preview-{$suffix}@example.test",
    'username' => "preview-{$suffix}",
    'name' => 'Preview Tester',
]);
$previewRecipient = [
    'id' => (int) $pdo->lastInsertId(),
    'email' => "preview-{$suffix}@example.test",
    'name' => 'Preview Tester',
];
$service->notify($previewRecipient, 'Neue Anfrage', 'Neue Buchungsanfrage', 'pitch',
    BookingNotificationService::noticeBody('Bitte beachten.', [
        ['Kategorie', 'Spiel / U12-1'], ['Datum / Uhrzeit', '01.08.2031, 16:00 Uhr'],
        ['Hinweis', 'Treffpunkt am Eingang'], ['Änderungen', 'Platz geändert'],
    ]), $future(72));
$notify('Dringender Wiederholungsversuch', $future(2));
$preview = $service->manualDeliveryPreview();
if (count($preview) !== 3
    || $service->pendingMailCount() !== count($preview)
    || str_contains(Views::dashboard(['role' => 'manager'], [], 'csrf'), 'Mails versenden')
    || !str_contains(Views::bookingMails([], [
        'items' => [], 'page' => 1, 'page_count' => 1,
    ], 1, $service->pendingMailCount(), 'csrf'), 'data-pending-mail-count>3</span>')
    || $preview[0]['recipient_email'] !== $recipient['email']
    || $preview[0]['subject'] !== 'Dringender Wiederholungsversuch'
    || $preview[1]['recipient_email'] !== $recipient['email']
    || $preview[1]['subject'] !== 'Buchungsübersicht'
    || !str_contains($preview[1]['body'], 'Künftiger Termin 1')
    || !str_contains($preview[1]['body'], 'Künftiger Termin 2')
    || $preview[2]['recipient_email'] !== $previewRecipient['email']
    || !str_contains($preview[2]['body'], "Bitte beachten.\n\nKategorie: Spiel / U12-1")
    || !str_contains($preview[2]['body'], 'Hinweis: Treffpunkt am Eingang')
    || !str_contains($preview[2]['body'], 'Änderungen: Platz geändert')
    || !str_contains($preview[2]['body'], '[Link wird beim Versand erstellt]')
    || (int) $pdo->query('SELECT COUNT(*) FROM booking_access_tokens')->fetchColumn() !== $tokenCount
    || count($mailer->messages) !== 1) {
    throw new RuntimeException('Manual preview must list actual urgent and digest emails by recipient and include booking details without sending.');
}
$pdo->prepare(
    "INSERT INTO booking_notification_digest_runs (recipient_id, digest_date, status, claimed_at, next_attempt_at)
     VALUES (?, ?, 'sending', ?, ?)"
)->execute([
    $previewRecipient['id'], $testNow->format('Y-m-d'),
    $testNow->format('Y-m-d H:i:s'), $testNow->format('Y-m-d H:i:s'),
]);
if ($service->pendingMailCount() !== 2 || count($service->manualDeliveryPreview()) !== 2) {
    throw new RuntimeException('A digest currently being sent must be excluded from the button count and preview.');
}
$pdo->prepare(
    "UPDATE booking_notifications SET status = 'sending', claimed_at = ?
     WHERE status = 'pending' AND impact_at > ?"
)->execute([$testNow->format('Y-m-d H:i:s'), $secondsFromNow(48 * 3600)->format('Y-m-d H:i:s')]);
$urgentOnly = Views::dashboard(['role' => 'manager'], [], 'csrf');
if ($service->pendingMailCount() !== 1 || count($service->manualDeliveryPreview()) !== 1
    || str_contains($urgentOnly, 'Mails versenden')
    || !str_contains(Views::bookingMails([], [
        'items' => [], 'page' => 1, 'page_count' => 1,
    ], 1, $service->pendingMailCount(), 'csrf'), 'data-pending-mail-count>1</span>')) {
    throw new RuntimeException('Urgent retry emails must keep the Mailversand button enabled when no digest emails are available.');
}
$pdo->rollBack();
$digestResult = $sendNow();
if ($digestResult['sent_recipients'] !== 1 || $digestResult['sent_notifications'] !== 2
    || count($mailer->messages) !== 2
    || $mailer->messages[1]['subject'] !== 'Buchungsübersicht'
    || !str_contains($mailer->messages[1]['html'], 'Buchungsübersicht</h1>')) {
    throw new RuntimeException('Manual digest delivery must group pending notifications per recipient.');
}
$sentTextWithoutLinks = preg_replace(
    '/(?<=Buchung öffnen:\n)[^\n]+/', '[Link wird beim Versand erstellt]', $mailer->messages[1]['text']
);
if ($pendingPreview[0]['body'] !== $sentTextWithoutLinks) {
    throw new RuntimeException('The expanded preview must match the email text, except for delivery links.');
}
$archived = $service->deliveryHistory()['items'];
$archiveDigest = array_values(array_filter($archived, static fn(array $mail): bool => $mail['subject'] === 'Buchungsübersicht'));
if (count($archiveDigest) !== 1
    || $archiveDigest[0]['body'] !== str_replace('[Link wird beim Versand erstellt]', '[Persönlicher Link entfernt]', $sentTextWithoutLinks)) {
    throw new RuntimeException('A grouped delivery must be archived once without personal access links.');
}
$sendNow();
if (count($mailer->messages) !== 2) {
    throw new RuntimeException('Already sent notifications must not be sent again.');
}

$notify('Nach erstem Digest neu vorgemerkt', $future(72));
if ($service->pendingMailCount() !== 1) {
    throw new RuntimeException('New unsent entries must remain available for manual delivery after a digest.');
}
$queuedDigest = $pdo->prepare(
    "SELECT id FROM booking_notifications
     WHERE recipient_id = :recipient_id AND subject = 'Nach erstem Digest neu vorgemerkt' AND status = 'pending'"
);
$queuedDigest->execute(['recipient_id' => $recipient['id']]);
$queuedDigestId = (int) $queuedDigest->fetchColumn();
$pdo->prepare('UPDATE booking_notifications SET digest_at = :digest_at WHERE id = :id')
    ->execute([
        'digest_at' => (new DateTimeImmutable('now', $zone))->modify('-1 minute')->format('Y-m-d H:i:s'),
        'id' => $queuedDigestId,
    ]);
$service->processScheduled();
if (count($mailer->messages) !== 2 || $service->pendingMailCount() !== 1) {
    throw new RuntimeException('The automatic digest must respect the one-per-day limit after a manual send.');
}
$secondDigest = $sendNow();
if ($secondDigest['sent_notifications'] !== 1 || count($mailer->messages) !== 3
    || !str_contains($mailer->messages[2]['text'], 'Nach erstem Digest neu vorgemerkt')
    || str_contains($mailer->messages[2]['text'], 'Künftiger Termin 1')) {
    throw new RuntimeException('Manual delivery must be allowed to send new unsent entries again the same day.');
}
$service->processScheduled();
$sendNow();
if (count($mailer->messages) !== 3) {
    throw new RuntimeException('Repeated manual delivery must not resend already delivered entries.');
}
$notify('Nach manuellem Digest', $future(72));
$queued = $pdo->query(
    "SELECT id FROM booking_notifications
     WHERE recipient_id = " . (int) $recipient['id'] . " AND subject = 'Nach manuellem Digest' AND status = 'pending'"
)->fetchColumn();
$pdo->prepare('UPDATE booking_notifications SET impact_at = :impact_at WHERE id = :id')
    ->execute(['impact_at' => $future(47), 'id' => $queued]);
$service->processScheduled();
if (count($mailer->messages) !== 4) {
    throw new RuntimeException('A queued notification must be sent immediately when its event enters the 48-hour window.');
}

$mailer->failNext = true;
$notify('Sofortversand mit Fehler', $future(12));
$service->processScheduled();
$pending = $pdo->prepare(
    "SELECT COUNT(*) FROM booking_notifications
     WHERE recipient_id = :recipient_id AND status = 'pending'"
);
$pending->execute(['recipient_id' => $recipient['id']]);
if ((int) $pending->fetchColumn() !== 1) {
    throw new RuntimeException('A failed delivery must remain pending for retry.');
}
$retryResult = $sendNow();
if ($retryResult['sent_notifications'] !== 1) {
    throw new RuntimeException('Manual sending must retry a failed urgent notification.');
}

$messageCount = count($mailer->messages);
$pdo->beginTransaction();
$transactionErrors = $notify('Sofortversand nach Commit', $future(8));
if ($transactionErrors !== [] || count($mailer->messages) !== $messageCount) {
    $pdo->rollBack();
    throw new RuntimeException('Urgent notifications must wait until their transaction commits.');
}
$pdo->commit();
$service->processScheduled();
if (count($mailer->messages) !== $messageCount + 1) {
    throw new RuntimeException('An urgent notification queued in a transaction must send after commit.');
}

$users = new UserService($pdo, new Mailer($config), $config);
$betaUser = ['name' => 'Tester', 'role' => 'trainer', 'is_beta_user' => true, 'push_notifications_enabled' => false];
$betaLayout = Views::layout('Test', '', $betaUser, 'csrf', 'http://localhost');
$regularLayout = Views::layout('Test', '', array_merge($betaUser, ['is_beta_user' => false]), 'csrf', 'http://localhost');
$betaProfile = Views::profile($betaUser, 'csrf');
if (!str_contains($betaLayout, 'data-own-push') || !str_contains($betaLayout, '>Beta</span>')
    || !str_contains($betaLayout, 'id="own-push-dialog"') || !str_contains($betaLayout, 'data-push-controls')
    || !str_contains($betaLayout, 'action="/?action=push-settings-update"')
    || !str_contains($betaLayout, 'id="profile-push-notifications" name="push_notifications_enabled" value="1">')
    || str_contains($regularLayout, 'data-own-push') || str_contains($regularLayout, 'id="own-push-dialog"')
    || str_contains($betaProfile, 'data-push-controls') || str_contains($betaProfile, 'name="push_notifications_enabled"')
    || str_contains($betaProfile, 'name="is_beta_user"')) {
    throw new RuntimeException('Push settings must be separate from the profile and visible only to beta users.');
}
$profile = static fn(int $enabled): string => Views::profile([
    'name' => 'Notification Tester', 'username' => 'test', 'email' => 'notifications@example.test',
    'booking_notifications_enabled' => $enabled,
], 'csrf');
if (!str_contains($profile(1), 'id="profile-booking-notifications" name="booking_notifications_enabled" value="1" checked')
    || !str_contains($profile(0), 'id="profile-booking-notifications" name="booking_notifications_enabled" value="1">')) {
    throw new RuntimeException('The profile must show the saved booking notification preference.');
}
$notify('Vor Abschaltung vorgemerkt', $future(72));
$users->updateOwnProfile($recipient['id'], $recipient['email'], $recipient['name'], '', null, false);
$userRows = $users->all();
$userView = Views::users($userRows, 'csrf', 0);
if (!str_contains($userView, 'data-user-booking-notifications="false"')
    || !str_contains($userView, 'id="user-edit-booking-notifications" name="booking_notifications_enabled"')
    || !str_contains($userView, 'data-user-beta="true"')
    || !str_contains($userView, 'name="is_beta_user"')
    || !str_contains($userView, '>Beta</span>')) {
    throw new RuntimeException('User administration must display the saved booking notification preference.');
}
$notify('Abgeschaltet dringend', $future(1));
$notify('Abgeschaltet vorgemerkt', $future(72));
$afterDisable = count($mailer->messages);
$sendNow();
$service->processScheduled();
if (count($mailer->messages) !== $afterDisable || $service->pendingMailCount() !== 0) {
    throw new RuntimeException('Disabled booking notifications must discard queued mail and suppress new mail.');
}
$pdo->prepare("UPDATE users SET password_hash = 'test-hash' WHERE id = ?")->execute([$recipient['id']]);
$users->updateDetails($recipient['id'], $recipient['email'], $recipient['name'], 'manager', 'active', 0, '', null, true);
$sendNow();
if (count($mailer->messages) !== $afterDisable) {
    throw new RuntimeException('Re-enabling notifications must not deliver discarded mail.');
}
$notify('Nach Aktivierung dringend', $future(1));
$service->processScheduled();
if (count($mailer->messages) !== $afterDisable + 1) {
    throw new RuntimeException('New booking notifications must be delivered after re-enabling.');
}
$notify('Vor Admin-Abschaltung vorgemerkt', $future(72));
$users->updateDetails($recipient['id'], $recipient['email'], $recipient['name'], 'manager', 'active', 0, '', null, false);
$users->updateOwnProfile($recipient['id'], $recipient['email'], $recipient['name'], '', null, true);
$sendNow();
if (count($mailer->messages) !== $afterDisable + 1 || $service->pendingMailCount() !== 0) {
    throw new RuntimeException('Admin opt-out must discard pending mail even if the user re-enables it.');
}

$trainerSuffix = bin2hex(random_bytes(5));
$insertTrainer = $pdo->prepare(
    "INSERT INTO users (email, username, name, role, status)
     VALUES (:email, :username, :name, 'trainer', 'active')"
);
$insertTrainer->execute([
    'email' => "trainer-{$trainerSuffix}@example.test",
    'username' => "trainer-{$trainerSuffix}",
    'name' => 'Trainer Tester',
]);
$trainerId = (int) $pdo->lastInsertId();
$pdo->prepare("UPDATE users SET password_hash = 'test-hash' WHERE id = ?")->execute([$trainerId]);
$teamName = "Notification Team {$trainerSuffix}";
$pdo->prepare('INSERT INTO teams (name) VALUES (:name)')->execute(['name' => $teamName]);
$teamId = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO user_teams (user_id, team_id) VALUES (:user_id, :team_id)')
    ->execute(['user_id' => $trainerId, 'team_id' => $teamId]);
$resourceName = "Notification Pitch {$trainerSuffix}";
$pdo->prepare(
    'INSERT INTO resources (category_id, name, is_booking_pitch)
     SELECT id, :name, 0 FROM resource_categories WHERE code = \'pitch\''
)->execute(['name' => $resourceName]);
$resourceId = (int) $pdo->lastInsertId();
$start = (new DateTimeImmutable('+10 days', $zone))->setTime(16, 0);
$bookingService = new BookingService($pdo, new Mailer($config), $config);
$created = $bookingService->create([
    'event_type' => 'training',
    'resource_mode' => 'pitch',
    'resource_ids' => [$resourceId],
    'team_id' => (string) $teamId,
    'title' => 'Von der Verwaltung angelegt',
    'starts_at' => $start->format('Y-m-d\TH:i'),
    'ends_at' => $start->modify('+90 minutes')->format('Y-m-d\TH:i'),
    'frequency' => 'none',
], ['id' => $recipient['id'], 'role' => 'manager']);
$linkedBooking = $bookingService->bookingLinkDetails(
    (int) $created['occurrence_id'],
    ['id' => $trainerId, 'role' => 'trainer']
);
if ($linkedBooking === null || $linkedBooking['is_request']
    || $linkedBooking['status'] !== 'confirmed'
    || $bookingService->requestLinkDetails((int) $created['occurrence_id'], [
        'id' => $trainerId, 'role' => 'trainer',
    ]) !== null) {
    throw new RuntimeException('Email links must resolve manager-created bookings without treating them as requests.');
}
$createdNotice = $pdo->prepare(
    "SELECT heading, body, status FROM booking_notifications
     WHERE recipient_id = :recipient_id AND target_occurrence_id = :occurrence_id"
);
$createdNotice->execute([
    'recipient_id' => $trainerId,
    'occurrence_id' => $created['occurrence_id'],
]);
$createdNotice = $createdNotice->fetch(PDO::FETCH_ASSOC);
if ($createdNotice === false || $createdNotice['heading'] !== 'Neuer Termin angelegt'
    || $createdNotice['status'] !== 'pending'
    || !str_contains($createdNotice['body'], $teamName)) {
    throw new RuntimeException('A trainer must be notified when a manager creates a team booking.');
}
$coalescingService = new BookingNotificationService($pdo, new FakeNotificationMailer(), $config);
$coalescingService->notify(
    ['id' => $trainerId, 'email' => "trainer-{$trainerSuffix}@example.test", 'name' => 'Trainer Tester'],
    'Buchung geändert', 'Buchung geändert', 'pitch', 'Änderungen: 17:00 Uhr',
    $future(72), (int) $created['occurrence_id']
);
$coalescingService->notify(
    ['id' => $trainerId, 'email' => "trainer-{$trainerSuffix}@example.test", 'name' => 'Trainer Tester'],
    'Buchung geändert', 'Buchung geändert', 'pitch', 'Änderungen: 18:00 Uhr',
    $future(72), (int) $created['occurrence_id']
);
$coalescedTrainerQuery = $pdo->prepare(
    "SELECT body FROM booking_notifications
     WHERE recipient_id = ? AND target_occurrence_id = ? AND heading = 'Buchung geändert'
       AND status = 'pending'"
);
$coalescedTrainerQuery->execute([$trainerId, $created['occurrence_id']]);
$coalescedTrainerNotices = $coalescedTrainerQuery->fetchAll(PDO::FETCH_COLUMN);
if (count($coalescedTrainerNotices) !== 1 || $coalescedTrainerNotices[0] !== 'Änderungen: 18:00 Uhr') {
    throw new RuntimeException('Unsent trainer updates for one appointment must collapse to its latest details: '
        . json_encode($coalescedTrainerNotices, JSON_THROW_ON_ERROR));
}
$pdo->prepare(
    "UPDATE booking_notifications SET status = 'sent'
     WHERE recipient_id = ? AND target_occurrence_id = ? AND heading = 'Buchung geändert' AND status = 'pending'"
)->execute([$trainerId, $created['occurrence_id']]);
$coalescingService->notify(
    ['id' => $trainerId, 'email' => "trainer-{$trainerSuffix}@example.test", 'name' => 'Trainer Tester'],
    'Buchung geändert', 'Buchung geändert', 'pitch', 'Änderungen: 19:00 Uhr',
    $future(72), (int) $created['occurrence_id']
);
$coalescedTrainerQuery->execute([$trainerId, $created['occurrence_id']]);
$coalescedTrainerNotices = $coalescedTrainerQuery->fetchAll(PDO::FETCH_COLUMN);
if (count($coalescedTrainerNotices) !== 1 || $coalescedTrainerNotices[0] !== 'Änderungen: 19:00 Uhr') {
    throw new RuntimeException('A trainer update after delivery must be queued as a new message.');
}
$pdo->prepare(
    "UPDATE booking_notifications SET status = 'cancelled'
     WHERE recipient_id = ? AND target_occurrence_id = ? AND heading = 'Buchung geändert' AND status = 'pending'"
)->execute([$trainerId, $created['occurrence_id']]);
$requestTestStartId = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM booking_notifications')->fetchColumn();
$pdo->prepare(
    "INSERT INTO users (email, username, name, role, status) VALUES (?, ?, 'Zweiter Verwalter', 'manager', 'active')"
)->execute(["manager-{$trainerSuffix}@example.test", "manager-{$trainerSuffix}"]);
$secondManagerId = (int) $pdo->lastInsertId();
$requestData = [
    'event_type' => 'training', 'resource_mode' => 'pitch', 'resource_ids' => [$resourceId],
    'team_id' => (string) $teamId, 'title' => 'Alter Anfragehinweis',
    'starts_at' => $start->modify('+4 days')->format('Y-m-d\TH:i'),
    'ends_at' => $start->modify('+4 days +90 minutes')->format('Y-m-d\TH:i'),
    'frequency' => 'none',
];
$pendingRequest = $bookingService->create($requestData, ['id' => $trainerId, 'role' => 'trainer']);
$pdo->prepare(
    "UPDATE booking_notifications SET status = 'sending', digest_at = '2030-01-01 16:00:00'
     WHERE recipient_id = ? AND target_occurrence_id = ? AND status = 'pending'"
)->execute([$recipient['id'], $pendingRequest['occurrence_id']]);
$bookingService->editPendingRequest($pendingRequest['occurrence_id'], array_replace($requestData, [
    'title' => 'Aktueller Anfragehinweis', 'scope' => 'one',
]), ['id' => $trainerId, 'role' => 'trainer']);
$pendingManagerNotifications = $pdo->prepare(
    "SELECT body FROM booking_notifications WHERE recipient_id = ? AND target_occurrence_id = ?
     AND requires_action = 1 AND status = 'pending'"
);
$pendingManagerNotifications->execute([$recipient['id'], $pendingRequest['occurrence_id']]);
$updatedNotices = $pendingManagerNotifications->fetchAll(PDO::FETCH_COLUMN);
if (count($updatedNotices) !== 1 || !str_contains($updatedNotices[0], 'Aktueller Anfragehinweis')
    || str_contains($updatedNotices[0], 'Alter Anfragehinweis')) {
    throw new RuntimeException('An edited request must replace the queued manager notification with its current details.');
}
$scheduleQuery = $pdo->prepare(
    "SELECT digest_at FROM booking_notifications WHERE recipient_id = ? AND target_occurrence_id = ?
     AND requires_action = 1 AND status = 'pending'"
);
$scheduleQuery->execute([$recipient['id'], $pendingRequest['occurrence_id']]);
if ($scheduleQuery->fetchColumn() !== '2030-01-01 16:00:00') {
    throw new RuntimeException('Updating a queued request must preserve its existing digest schedule.');
}
$pendingManagerNotifications->execute([$secondManagerId, $pendingRequest['occurrence_id']]);
if (count($pendingManagerNotifications->fetchAll(PDO::FETCH_COLUMN)) !== 1) {
    throw new RuntimeException('All managers with queued notifications must receive the updated request.');
}
$bookingService->editPendingRequest($pendingRequest['occurrence_id'], array_replace($requestData, [
    'title' => 'Aktueller Anfragehinweis', 'scope' => 'one',
]), ['id' => $recipient['id'], 'role' => 'manager'], true);
$pendingManagerNotifications->execute([$recipient['id'], $pendingRequest['occurrence_id']]);
if ($pendingManagerNotifications->fetchAll(PDO::FETCH_COLUMN) !== []) {
    throw new RuntimeException('An approved request must not leave a queued action notification for managers.');
}
$pendingManagerNotifications->execute([$secondManagerId, $pendingRequest['occurrence_id']]);
if ($pendingManagerNotifications->fetchAll(PDO::FETCH_COLUMN) !== []) {
    throw new RuntimeException('Approval must cancel action notifications for all managers.');
}
$pdo->prepare("UPDATE booking_notifications SET status = 'cancelled' WHERE target_occurrence_id = ? AND status = 'pending'")
    ->execute([$pendingRequest['occurrence_id']]);
$editable = $bookingService->editableOccurrence($pendingRequest['occurrence_id'], ['id' => $trainerId, 'role' => 'trainer']);
$changeInput = array_replace($editable, [
    'starts_at' => $start->modify('+4 days +1 hour')->format('Y-m-d\TH:i'),
    'ends_at' => $start->modify('+4 days +150 minutes')->format('Y-m-d\TH:i'),
    'scope' => 'one', 'frequency' => 'none',
    'combined_title' => implode(' – ', array_filter([$editable['team_name'], $editable['title']])),
    'original_title' => $editable['title'],
    'original_team_name' => $editable['team_name'] ?? '',
    'original_private_notes' => $editable['private_notes'] ?? '',
    'private_notes' => $editable['private_notes'] ?? '',
    'cabin_ids' => [],
]);
$bookingService->requestConfirmedChange($pendingRequest['occurrence_id'], $changeInput, ['id' => $trainerId, 'role' => 'trainer']);
$pendingManagerNotifications->execute([$recipient['id'], $pendingRequest['occurrence_id']]);
$changeNotices = $pendingManagerNotifications->fetchAll(PDO::FETCH_COLUMN);
if (count($changeNotices) !== 1 || !str_contains($changeNotices[0], '17:00 – 18:30 Uhr')) {
    throw new RuntimeException('An open change request must show its proposed time in the queued manager notification.');
}
$editableChange = $bookingService->editableOccurrence($pendingRequest['occurrence_id'], ['id' => $trainerId, 'role' => 'trainer']);
$bookingService->requestConfirmedChange($pendingRequest['occurrence_id'], array_replace($changeInput, [
    'pending_version' => $editableChange['pending_version'],
    'change_snapshot' => $editableChange['change_snapshot'],
    'starts_at' => $start->modify('+4 days +2 hours')->format('Y-m-d\TH:i'),
    'ends_at' => $start->modify('+4 days +210 minutes')->format('Y-m-d\TH:i'),
]), ['id' => $trainerId, 'role' => 'trainer']);
$pendingManagerNotifications->execute([$recipient['id'], $pendingRequest['occurrence_id']]);
$changeNotices = $pendingManagerNotifications->fetchAll(PDO::FETCH_COLUMN);
if (count($changeNotices) !== 1 || !str_contains($changeNotices[0], '18:00 – 19:30 Uhr')
    || str_contains($changeNotices[0], '17:00 – 18:30 Uhr')) {
    throw new RuntimeException('A revised change request must replace the queued proposal.');
}
$changeRequests = $bookingService->changeRequests(['id' => $recipient['id'], 'role' => 'manager']);
$changeRequest = array_values(array_filter($changeRequests, static fn(array $request): bool =>
    (int) $request['occurrence_id'] === (int) $pendingRequest['occurrence_id']
))[0];
$bookingService->decideConfirmedChange((int) $changeRequest['id'], ['id' => $recipient['id'], 'role' => 'manager'],
    false, 'Nicht möglich', $changeRequest['version']);
$pendingManagerNotifications->execute([$recipient['id'], $pendingRequest['occurrence_id']]);
if ($pendingManagerNotifications->fetchAll(PDO::FETCH_COLUMN) !== []) {
    throw new RuntimeException('A rejected change request must not leave a queued action notification.');
}
$editableChange = $bookingService->editableOccurrence($pendingRequest['occurrence_id'], ['id' => $trainerId, 'role' => 'trainer']);
$bookingService->requestConfirmedChange($pendingRequest['occurrence_id'], array_replace($changeInput, [
    'pending_version' => $editableChange['pending_version'],
    'change_snapshot' => $editableChange['change_snapshot'],
]), ['id' => $trainerId, 'role' => 'trainer']);
$changeRequests = $bookingService->changeRequests(['id' => $recipient['id'], 'role' => 'manager']);
$changeRequest = array_values(array_filter($changeRequests, static fn(array $request): bool =>
    (int) $request['occurrence_id'] === (int) $pendingRequest['occurrence_id']
))[0];
$bookingService->deleteOwnChangeRequest((int) $changeRequest['id'], $changeRequest['version'],
    ['id' => $trainerId, 'role' => 'trainer']);
$pendingManagerNotifications->execute([$recipient['id'], $pendingRequest['occurrence_id']]);
if ($pendingManagerNotifications->fetchAll(PDO::FETCH_COLUMN) !== []) {
    throw new RuntimeException('A withdrawn change request must not leave a queued action notification.');
}
$pdo->prepare("UPDATE booking_notifications SET status = 'cancelled' WHERE id > ? AND status = 'pending'")
    ->execute([$requestTestStartId]);
$pdo->prepare('DELETE FROM booking_groups WHERE id = ?')->execute([$pendingRequest['group_id']]);
$partialSeries = $bookingService->create(array_replace($requestData, [
    'starts_at' => $start->modify('+8 days')->format('Y-m-d\TH:i'),
    'ends_at' => $start->modify('+8 days +90 minutes')->format('Y-m-d\TH:i'),
    'frequency' => 'daily', 'interval' => 1, 'limit_type' => 'count', 'count' => 3,
]), ['id' => $trainerId, 'role' => 'trainer']);
$seriesAssignments = $bookingService->pendingSeriesAssignmentIds($partialSeries['occurrence_id'], ['id' => $recipient['id'], 'role' => 'manager']);
$bookingService->approve([$seriesAssignments[0]], ['id' => $recipient['id'], 'role' => 'manager']);
$queuedSeries = $pdo->prepare(
    "SELECT n.body, n.target_occurrence_id FROM booking_notifications n
     JOIN booking_occurrences o ON o.id = n.target_occurrence_id
     WHERE o.group_id = ? AND n.recipient_id = ? AND n.requires_action = 1 AND n.status = 'pending'"
);
$queuedSeries->execute([$partialSeries['group_id'], $recipient['id']]);
$remainingSeriesNotices = $queuedSeries->fetchAll(PDO::FETCH_ASSOC);
if (count($remainingSeriesNotices) !== 1
    || (int) $remainingSeriesNotices[0]['target_occurrence_id'] === (int) $partialSeries['occurrence_id']
    || !str_contains($remainingSeriesNotices[0]['body'], 'Betroffene Termine","2"')) {
    throw new RuntimeException('Partial approval must retain a current notification for the remaining series requests.');
}
$bookingService->reject([$seriesAssignments[1]], ['id' => $recipient['id'], 'role' => 'manager'], 'Test');
$queuedSeries->execute([$partialSeries['group_id'], $recipient['id']]);
$remainingSeriesNotices = $queuedSeries->fetchAll(PDO::FETCH_ASSOC);
if (count($remainingSeriesNotices) !== 1
    || (int) $remainingSeriesNotices[0]['target_occurrence_id'] === (int) $partialSeries['occurrence_id']
    || str_contains($remainingSeriesNotices[0]['body'], 'Betroffene Termine')) {
    throw new RuntimeException('Partial rejection must retain only the last open series request.');
}
$bookingService->approve([$seriesAssignments[2]], ['id' => $recipient['id'], 'role' => 'manager']);
$queuedSeries->execute([$partialSeries['group_id'], $recipient['id']]);
if ($queuedSeries->fetchAll(PDO::FETCH_ASSOC) !== []) {
    throw new RuntimeException('A fully decided series must leave no action notification.');
}
$pdo->prepare(
    "INSERT INTO resources (category_id, name) SELECT id, ? FROM resource_categories WHERE code = 'bus'"
)->execute(["Notification Bus {$trainerSuffix}"]);
$busId = (int) $pdo->lastInsertId();
$busData = array_replace($requestData, [
    'event_type' => 'bus', 'resource_mode' => 'bus', 'resource_ids' => [$busId],
    'title' => 'Altes Fahrtziel',
    'starts_at' => $start->modify('+12 days')->format('Y-m-d\TH:i'),
    'ends_at' => $start->modify('+12 days +90 minutes')->format('Y-m-d\TH:i'),
]);
$busRequest = $bookingService->create($busData, ['id' => $trainerId, 'role' => 'trainer']);
$bookingService->editPendingRequest($busRequest['occurrence_id'], array_replace($busData, [
    'title' => 'Neues Fahrtziel', 'scope' => 'one',
]), ['id' => $trainerId, 'role' => 'trainer']);
$pendingManagerNotifications->execute([$recipient['id'], $busRequest['occurrence_id']]);
$busNotices = $pendingManagerNotifications->fetchAll(PDO::FETCH_COLUMN);
if (count($busNotices) !== 1 || !str_contains($busNotices[0], 'Neues Fahrtziel')
    || str_contains($busNotices[0], 'Altes Fahrtziel')) {
    throw new RuntimeException('Vehicle request changes must replace outdated manager notifications.');
}
$busAssignments = $bookingService->pendingSeriesAssignmentIds($busRequest['occurrence_id'], ['id' => $recipient['id'], 'role' => 'manager']);
$bookingService->reject($busAssignments, ['id' => $recipient['id'], 'role' => 'manager'], 'Test');
$pendingManagerNotifications->execute([$recipient['id'], $busRequest['occurrence_id']]);
if ($pendingManagerNotifications->fetchAll(PDO::FETCH_COLUMN) !== []) {
    throw new RuntimeException('Rejected vehicle requests must not leave action notifications.');
}
$splitSeries = $bookingService->create(array_replace($requestData, [
    'starts_at' => $start->modify('+20 days')->format('Y-m-d\TH:i'),
    'ends_at' => $start->modify('+20 days +90 minutes')->format('Y-m-d\TH:i'),
    'frequency' => 'daily', 'interval' => 1, 'limit_type' => 'count', 'count' => 3,
]), ['id' => $trainerId, 'role' => 'trainer']);
$occurrenceQuery = $pdo->prepare('SELECT id FROM booking_occurrences WHERE group_id = ? ORDER BY starts_at');
$occurrenceQuery->execute([$splitSeries['group_id']]);
$splitIds = array_map('intval', $occurrenceQuery->fetchAll(PDO::FETCH_COLUMN));
$bookingService->editPendingRequest($splitIds[1], array_replace($requestData, [
    'title' => 'Geänderter Einzeltermin', 'scope' => 'one',
    'starts_at' => $start->modify('+21 days')->format('Y-m-d\TH:i'),
    'ends_at' => $start->modify('+21 days +90 minutes')->format('Y-m-d\TH:i'),
]), ['id' => $trainerId, 'role' => 'trainer']);
$splitGroupsQuery = $pdo->prepare(
    'SELECT DISTINCT group_id FROM booking_occurrences WHERE id IN (?, ?, ?) ORDER BY group_id'
);
$splitGroupsQuery->execute($splitIds);
$splitGroupIds = array_map('intval', $splitGroupsQuery->fetchAll(PDO::FETCH_COLUMN));
if (count($splitGroupIds) !== 2) {
    throw new RuntimeException('Editing a single occurrence must split this series fixture.');
}
$splitNotices = [];
foreach ($splitGroupIds as $groupId) {
    $queuedSeries->execute([$groupId, $recipient['id']]);
    $splitNotices = array_merge($splitNotices, $queuedSeries->fetchAll(PDO::FETCH_ASSOC));
}
if (count($splitNotices) !== 2 || count(array_filter($splitNotices, static fn(array $notice): bool =>
    str_contains($notice['body'], 'Geänderter Einzeltermin')
)) !== 1) {
    throw new RuntimeException('Splitting a series must retain current notifications for both open parts.');
}
$splitAssignment = $bookingService->pendingSeriesAssignmentIds($splitIds[0], ['id' => $recipient['id'], 'role' => 'manager']);
$bookingService->deletePendingRequests([$splitAssignment[0]], ['id' => $trainerId, 'role' => 'trainer']);
$queuedSeries->execute([$splitSeries['group_id'], $recipient['id']]);
$remainingAfterDelete = $queuedSeries->fetchAll(PDO::FETCH_ASSOC);
if (count($remainingAfterDelete) !== 1
    || (int) $remainingAfterDelete[0]['target_occurrence_id'] !== $splitIds[2]) {
    throw new RuntimeException('Deleting the first series occurrence must retain a notice for the remaining request.');
}
$deleteDay = $start->modify('+22 days')->format('Y-m-d');
$bookingService->deleteInPeriod($deleteDay, $deleteDay, 'manual', ['id' => $recipient['id'], 'role' => 'admin']);
$queuedSeries->execute([$splitSeries['group_id'], $recipient['id']]);
if ($queuedSeries->fetchAll(PDO::FETCH_ASSOC) !== []) {
    throw new RuntimeException('Bulk deletion of the last open occurrence must cancel its action notification.');
}
$pdo->prepare("UPDATE booking_notifications SET status = 'cancelled' WHERE id > ? AND status = 'pending'")
    ->execute([$requestTestStartId]);
$pdo->prepare('DELETE FROM booking_groups WHERE id = ?')->execute([$partialSeries['group_id']]);
$pdo->prepare('DELETE FROM booking_groups WHERE id = ?')->execute([$busRequest['group_id']]);
$pdo->prepare('DELETE FROM booking_groups WHERE id = ?')->execute([$splitGroupIds[0]]);
$pdo->prepare('DELETE FROM booking_groups WHERE id = ?')->execute([$splitGroupIds[1]]);
$pdo->prepare('DELETE FROM resources WHERE id = ?')->execute([$busId]);
$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$secondManagerId]);
$matchStart = $start->modify('+1 day');
$match = $bookingService->create([
    'event_type' => 'match',
    'resource_mode' => 'pitch',
    'resource_ids' => [$resourceId],
    'team_id' => (string) $teamId,
    'opponent' => 'Gegner <Test>',
    'title' => 'Hinweis zum Spiel',
    'private_notes' => "Interne <Notiz>\nzweite Zeile",
    'starts_at' => $matchStart->format('Y-m-d\TH:i'),
    'ends_at' => $matchStart->modify('+90 minutes')->format('Y-m-d\TH:i'),
    'game_start_time' => $matchStart->modify('+30 minutes')->format('H:i'),
    'frequency' => 'none',
], ['id' => $trainerId, 'role' => 'trainer']);
$beforeDigest = count($mailer->messages);
$sendNow();
$matchMessages = array_values(array_filter(
    array_slice($mailer->messages, $beforeDigest),
    static fn(array $message): bool => $message['recipient'] === $recipient['email']
));
if (count($matchMessages) !== 1) {
    throw new RuntimeException('The match request must be included in the manager digest.');
}
$matchMail = $matchMessages[0];
$trainerMessages = array_values(array_filter(
    array_slice($mailer->messages, $beforeDigest),
    static fn(array $message): bool => $message['recipient'] === "trainer-{$trainerSuffix}@example.test"
));
if (count($trainerMessages) !== 1
    || !str_contains($trainerMessages[0]['html'], 'Neuer Termin angelegt</h1>')
    || !str_contains($trainerMessages[0]['html'], 'Kategorie</td><td style="padding:2px 0;font-size:16px;font-weight:bold">Training / ' . $teamName)
    || !str_contains($trainerMessages[0]['html'], 'Datum / Uhrzeit</td><td')
    || !str_contains($trainerMessages[0]['text'], 'Hinweis: Von der Verwaltung angelegt')) {
    throw new RuntimeException('Trainer notifications must use the same compact booking layout.');
}
if (!str_contains($matchMail['html'], 'aria-label="Platzbelegung"')
    || !str_contains($matchMail['html'], 'Neue Buchungsanfrage</h1>')
    || !str_contains($matchMail['html'], 'Hallo Notification Tester,')
    || !str_contains($matchMail['html'], 'eine neue Buchungsanfrage wartet auf Bearbeitung.')
    || !str_contains($matchMail['html'], 'Kategorie</td><td style="padding:2px 0;font-size:16px;font-weight:bold">Spiel / ' . $teamName . '</td></tr>')
    || strpos($matchMail['html'], 'Kategorie</td>') > strpos($matchMail['html'], 'Gegner</td>')
    || !str_contains($matchMail['html'], '<table role="presentation" cellspacing="0" cellpadding="0" style="font-size:14px')
    || !str_contains($matchMail['html'], 'Datum / Uhrzeit</td><td')
    || !str_contains($matchMail['html'], $matchStart->format('d.m.Y') . ', 16:00 – 17:30 Uhr')
    || str_contains($matchMail['html'], '(erster Termin)')
    || !str_contains($matchMail['html'], 'Gegner &lt;Test&gt;')
    || !str_contains($matchMail['html'], 'Interne &lt;Notiz&gt;<br>')
    || !str_contains($matchMail['text'], "Hallo Notification Tester,\n\nhier ist eine Übersicht über neue und geänderte Termine:\n\neine neue Buchungsanfrage wartet auf Bearbeitung.\n\nKategorie: Spiel / " . $teamName)
    || !str_contains($matchMail['text'], 'Anstoß: 16:30 Uhr')
    || !str_contains($matchMail['text'], 'Hinweis: Hinweis zum Spiel')) {
    throw new RuntimeException('Match requests must use a compact, escaped table headed by category and team.');
}
$seriesStart = $start->modify('+3 days');
$seriesUntil = $seriesStart->modify('+20 days');
$seriesInput = [
    'event_type' => 'training', 'resource_mode' => 'pitch', 'resource_ids' => [$resourceId],
    'team_id' => (string) $teamId, 'title' => 'Serientermin',
    'starts_at' => $seriesStart->format('Y-m-d\TH:i'),
    'ends_at' => $seriesStart->modify('+90 minutes')->format('Y-m-d\TH:i'),
    'frequency' => 'weekly', 'interval' => 1, 'limit_type' => 'until',
    'until' => $seriesUntil->format('Y-m-d'),
];
$seriesRequest = $bookingService->create($seriesInput, ['id' => $trainerId, 'role' => 'trainer']);
$seriesBooking = $bookingService->create($seriesInput, ['id' => $recipient['id'], 'role' => 'manager']);
$beforeSeriesDigest = count($mailer->messages);
$pdo->prepare(
    "UPDATE booking_notifications SET impact_at = :impact_at
     WHERE recipient_id = :recipient_id AND target_occurrence_id = :occurrence_id AND status = 'pending'"
)->execute([
    'impact_at' => $future(1),
    'recipient_id' => $recipient['id'],
    'occurrence_id' => $seriesRequest['occurrence_id'],
]);
$service->processScheduled();
$sendNow();
$seriesMessages = array_slice($mailer->messages, $beforeSeriesDigest);
if (count($seriesMessages) !== 2) {
    throw new RuntimeException('Both the trainer and manager must receive a series notification.');
}
foreach ($seriesMessages as $message) {
    $html = $message['html'];
    $text = $message['text'];
    if (!preg_match('/Wiederholung<\/td><td[^>]*>wöchentlich[^<]*<br>\s*bis '
        . preg_quote($seriesUntil->format('d.m.Y'), '/') . '<\/td>/', $html)
        || !str_contains($html, "Datum / Uhrzeit</td><td style=\"padding:2px 0\">" . $seriesStart->format('d.m.Y') . ", 16:00 – 17:30 Uhr<br>\n(erster Termin)</td>")
        || !str_contains($text, "Datum / Uhrzeit: " . $seriesStart->format('d.m.Y') . ", 16:00 – 17:30 Uhr\n(erster Termin)")
        || !str_contains($text, "\nbis " . $seriesUntil->format('d.m.Y'))
        || str_contains($html, $seriesUntil->format('Y-m-d'))
        || str_contains($text, $seriesUntil->format('Y-m-d'))) {
        throw new RuntimeException('Series notifications must show the German end date on a new line in the same cell.');
    }
}
$changedUntil = $seriesUntil->modify('+7 days');
$bookingService->editPendingRequest($seriesRequest['occurrence_id'], array_replace($seriesInput, [
    'until' => $changedUntil->format('Y-m-d'), 'scope' => 'all',
]), ['id' => $recipient['id'], 'role' => 'manager'], true);
$beforeChangedSeries = count($mailer->messages);
$sendNow();
$changedSeriesMessages = array_values(array_filter(
    array_slice($mailer->messages, $beforeChangedSeries),
    static fn(array $message): bool => $message['recipient'] === "trainer-{$trainerSuffix}@example.test"
));
if (count($changedSeriesMessages) !== 1
    || !str_contains($changedSeriesMessages[0]['html'], "<br>\nbis " . $changedUntil->format('d.m.Y'))
    || !str_contains($changedSeriesMessages[0]['html'], "<br>\nbis " . $seriesUntil->format('d.m.Y'))
    || str_contains($changedSeriesMessages[0]['text'], $seriesUntil->format('Y-m-d'))
    || str_contains($changedSeriesMessages[0]['text'], $changedUntil->format('Y-m-d'))) {
    throw new RuntimeException('Approval with changed recurrence must format both previous and new series end dates.');
}
// Serienänderung: jeder betroffene Termin wird genau einmal mit den gemeinsamen Änderungen genannt.
$editableSeries = $bookingService->create($seriesInput, ['id' => $recipient['id'], 'role' => 'manager']);
$sendNow();
$beforeSeriesEdit = count($mailer->messages);
$bookingService->editOccurrence($editableSeries['occurrence_id'], array_replace($seriesInput, [
    'starts_at' => $seriesStart->modify('+1 hour')->format('Y-m-d\TH:i'),
    'ends_at' => $seriesStart->modify('+150 minutes')->format('Y-m-d\TH:i'),
    'scope' => 'all',
]), ['id' => $recipient['id'], 'role' => 'manager']);
$sendNow();
$seriesEditText = implode("\n", array_column(array_filter(
    array_slice($mailer->messages, $beforeSeriesEdit),
    static fn(array $message): bool => $message['recipient'] === "trainer-{$trainerSuffix}@example.test"
), 'text'));
if (substr_count($seriesEditText, '• Uhrzeit: 16:00–17:30 Uhr → 17:00–18:30 Uhr') !== 1
    || !str_contains($seriesEditText, "3 Termine:\n")
    || substr_count($seriesEditText, $seriesStart->modify('+1 week')->format('d.m.Y')) !== 1
    || substr_count($seriesEditText, $seriesStart->modify('+2 weeks')->format('d.m.Y')) !== 1) {
    throw new RuntimeException('Series changes must list the affected dates once with their shared changes.');
}
$pdo->prepare('DELETE FROM booking_groups WHERE id = ?')->execute([$editableSeries['group_id']]);
$pdo->prepare('DELETE FROM booking_groups WHERE id IN (:request, :booking)')
    ->execute(['request' => $seriesRequest['group_id'], 'booking' => $seriesBooking['group_id']]);
$service->notify($recipient, 'Vorgemerkte Serie', 'Vorgemerkte Serie', 'pitch',
    BookingNotificationService::noticeBody('Ältere Buchung', [
        ['Kategorie', 'Training'],
        ['Datum / Uhrzeit (erster betroffener Termin)', '01.08.2031, 16:00 – 17:30 Uhr'],
        ['Datum (erster Termin)', '02.08.2031'],
        ['Wiederholung', 'wöchentlich, Intervall: 1, bis 2031-07-31'],
        ['Änderungen', "Datum (erster betroffener Termin): 01.08.2031\nWiederholung: wöchentlich, Intervall: 1, bis 2031-07-31 → monatlich, Intervall: 1, bis 2031-12-31\nHinweis: 2031-07-31"],
        ['Hinweis', '2031-07-31'],
    ]), $future(72));
$service->notify($recipient, 'Alte Spielserie', 'Alte Spielserie', 'pitch',
    BookingNotificationService::matchRequestBody('Spiel / Alt', [
        ['Datum / Uhrzeit (erster betroffener Termin)', '01.08.2030, 10:00 – 11:30 Uhr'],
        ['Wiederholung', 'wöchentlich, Intervall: 1, bis 2030-08-01'],
    ]), $future(72));
$service->notify($recipient, 'Alter Text', 'Alter Text', 'pitch',
    "Alte Buchung\nDatum (erster betroffener Termin): 01.01.2032\nWiederholung: täglich, Intervall: 1, bis 2032-01-02", $future(72));
$beforeLegacySeries = count($mailer->messages);
$sendNow();
$legacySeries = $mailer->messages[$beforeLegacySeries];
if (!str_contains($legacySeries['html'], "wöchentlich, Intervall: 1<br>\nbis 31.07.2031</td>")
    || !str_contains($legacySeries['html'], "wöchentlich, Intervall: 1<br>\nbis 31.07.2031 → monatlich, Intervall: 1<br>\nbis 31.12.2031")
    || !str_contains($legacySeries['html'], "wöchentlich, Intervall: 1<br>\nbis 01.08.2030</td>")
    || !str_contains($legacySeries['html'], "Wiederholung: täglich, Intervall: 1<br>\nbis 02.01.2032")
    || !str_contains($legacySeries['html'], "Datum / Uhrzeit</td><td style=\"padding:2px 0\">01.08.2031, 16:00 – 17:30 Uhr<br>\n(erster Termin)</td>")
    || !str_contains($legacySeries['text'], "Datum / Uhrzeit: 01.08.2030, 10:00 – 11:30 Uhr\n(erster Termin)")
    || !str_contains($legacySeries['text'], "Datum: 01.01.2032\n(erster Termin)")
    || !str_contains($legacySeries['text'], "Datum: 01.08.2031\n(erster Termin)")
    || !str_contains($legacySeries['text'], "Datum: 02.08.2031\n(erster Termin)")
    || str_contains($legacySeries['text'], 'erster betroffener Termin')
    || !str_contains($legacySeries['text'], "Hinweis: 2031-07-31")
    || !str_contains($legacySeries['html'], 'Hinweis</td><td style="padding:2px 0">2031-07-31</td>')) {
    throw new RuntimeException('Queued series mail must format recurrence dates without changing user-supplied text.');
}
$urgentStart = $matchStart->modify('+1 day');
$urgentMatch = $bookingService->create([
    'event_type' => 'match',
    'resource_mode' => 'pitch',
    'resource_ids' => [$resourceId],
    'team_id' => (string) $teamId,
    'opponent' => 'Anderer Gegner',
    'starts_at' => $urgentStart->format('Y-m-d\TH:i'),
    'ends_at' => $urgentStart->modify('+90 minutes')->format('Y-m-d\TH:i'),
    'game_start_time' => $urgentStart->modify('+30 minutes')->format('H:i'),
    'frequency' => 'none',
], ['id' => $trainerId, 'role' => 'trainer']);
$notify('Weitere Mitteilung', $future(72));
$pdo->prepare(
    "UPDATE booking_notifications SET impact_at = :impact_at
     WHERE recipient_id = :recipient_id AND status = 'pending'
       AND (target_occurrence_id = :occurrence_id OR subject = 'Weitere Mitteilung')"
)->execute([
    'impact_at' => $future(1),
    'recipient_id' => $recipient['id'],
    'occurrence_id' => $urgentMatch['occurrence_id'],
]);
$beforeUrgent = count($mailer->messages);
$service->processScheduled();
$urgentMessages = array_values(array_filter(
    array_slice($mailer->messages, $beforeUrgent),
    static fn(array $message): bool => $message['recipient'] === $recipient['email']
));
if (count($urgentMessages) !== 1
    || !str_contains($urgentMessages[0]['html'], 'Kategorie</td><td style="padding:2px 0;font-size:16px;font-weight:bold">Spiel / ' . $teamName . '</td>')
    || !str_contains($urgentMessages[0]['html'], 'eine neue Buchungsanfrage wartet auf Bearbeitung.')
    || !str_contains($urgentMessages[0]['html'], 'Anderer Gegner')
    || !str_contains($urgentMessages[0]['html'], 'Weitere Mitteilung')
    || !str_contains($urgentMessages[0]['text'], 'Datum / Uhrzeit:')) {
    throw new RuntimeException('Urgent match requests must retain their compact layout when grouped with other notices.');
}
$pdo->prepare('DELETE FROM booking_groups WHERE id = :id')->execute(['id' => $urgentMatch['group_id']]);
$pdo->prepare('DELETE FROM booking_groups WHERE id = :id')->execute(['id' => $match['group_id']]);
$vehicleName = "Notification Vehicle {$trainerSuffix}";
$pdo->prepare(
    'INSERT INTO resources (category_id, name) SELECT id, :name FROM resource_categories WHERE code = \'bus\''
)->execute(['name' => $vehicleName]);
$vehicleId = (int) $pdo->lastInsertId();
$vehicleStart = $matchStart->modify('+3 days');
$vehicleData = [
    'event_type' => 'bus', 'resource_mode' => 'bus', 'resource_ids' => [$vehicleId],
    'team_id' => (string) $teamId, 'title' => 'Fahrt zum Spiel', 'frequency' => 'none',
    'starts_at' => $vehicleStart->format('Y-m-d\TH:i'),
    'ends_at' => $vehicleStart->modify('+5 hours')->format('Y-m-d\TH:i'),
];
$trainerActor = ['id' => $trainerId, 'role' => 'trainer'];
$managerActor = ['id' => $recipient['id'], 'role' => 'manager'];
$expectMissingPurpose = static function (callable $action): void {
    try {
        $action();
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() === 'Bitte gib einen Fahrtzweck an.') {
            return;
        }
        throw $exception;
    }
    throw new RuntimeException('An empty vehicle purpose was accepted.');
};
foreach (['', " \u{00A0} "] as $emptyPurpose) {
    foreach ([$trainerActor, $managerActor] as $actor) {
        $expectMissingPurpose(fn() => $bookingService->create(
            array_replace($vehicleData, ['title' => $emptyPurpose]), $actor
        ));
    }
}
$vehicle = $bookingService->create($vehicleData, $trainerActor);
$vehicleDetails = $bookingService->editablePendingRequest($vehicle['occurrence_id'], $trainerActor);
if ($vehicleDetails['team_name'] !== $teamName || $vehicleDetails['title'] !== 'Fahrt zum Spiel'
    || $vehicleDetails['resource_ids'] !== [$vehicleId]) {
    throw new RuntimeException('Vehicle requests must retain the selected team and purpose.');
}
foreach ([
    ['team_id' => '', 'title' => 'Beschreibung'],
    ['team_id' => '99999999'],
    ['resource_ids' => []],
    ['resource_ids' => [$vehicleId, $resourceId]],
] as $invalid) {
    try {
        $bookingService->create(array_replace($vehicleData, $invalid), $trainerActor);
        throw new RuntimeException('Invalid vehicle request was accepted.');
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() === 'Invalid vehicle request was accepted.') {
            throw $exception;
        }
        foreach ([$trainerActor, $managerActor] as $actor) {
            $expectMissingPurpose(fn() => $bookingService->editPendingRequest(
                $vehicle['occurrence_id'], array_replace($vehicleData, ['title' => '', 'scope' => 'one']), $actor
            ));
        }
        $expectMissingPurpose(fn() => $bookingService->editPendingRequest(
            $vehicle['occurrence_id'], array_replace($vehicleData, ['title' => '', 'scope' => 'one']), $managerActor, true
        ));
        $assignment = $pdo->prepare('SELECT id FROM booking_resource_assignments WHERE occurrence_id = ?');
        $assignment->execute([$vehicle['occurrence_id']]);
        $assignmentId = (int) $assignment->fetchColumn();
        $pdo->prepare('UPDATE booking_occurrences SET title = ? WHERE id = ?')->execute(['', $vehicle['occurrence_id']]);
        $expectMissingPurpose(fn() => $bookingService->approve([$assignmentId], $managerActor));
        $pdo->prepare('UPDATE booking_occurrences SET title = ? WHERE id = ?')
            ->execute(['Fahrt zum Spiel', $vehicle['occurrence_id']]);
    }
}
$bookingService->editPendingRequest($vehicle['occurrence_id'], array_replace($vehicleData, [
    'title' => 'Fahrt zum Spiel', 'scope' => 'one',
]), $trainerActor);
$vehicleDetails = $bookingService->editablePendingRequest($vehicle['occurrence_id'], $trainerActor);
if ($vehicleDetails['team_name'] !== $teamName || $vehicleDetails['title'] !== 'Fahrt zum Spiel') {
    throw new RuntimeException('Editing a vehicle request must preserve the team and description.');
}
$bookingService->editPendingRequest($vehicle['occurrence_id'], array_replace($vehicleData, [
    'title' => 'Fahrt zum Spiel', 'scope' => 'one',
]), $managerActor, true);
$confirmedVehicle = $bookingService->editableOccurrence($vehicle['occurrence_id'], $trainerActor);
if ($confirmedVehicle['team_name'] !== $teamName || $confirmedVehicle['title'] !== 'Fahrt zum Spiel') {
    throw new RuntimeException('Approval must preserve the vehicle request team and description.');
}
$change = array_replace($vehicleData, [
    'title' => 'Aktualisierte Fahrt', 'combined_title' => 'Aktualisierte Fahrt',
    'original_title' => $confirmedVehicle['title'], 'original_team_name' => $teamName,
    'original_private_notes' => '', 'private_notes' => '', 'structured_text' => '1',
    'change_snapshot' => $confirmedVehicle['change_snapshot'], 'pending_version' => $confirmedVehicle['pending_version'],
    'scope' => 'one',
]);
$expectMissingPurpose(fn() => $bookingService->requestConfirmedChange(
    $vehicle['occurrence_id'], array_replace($change, ['title' => '', 'combined_title' => '']), $trainerActor
));
$expectMissingPurpose(fn() => $bookingService->editOwnText(
    $vehicle['occurrence_id'], array_replace($change, ['title' => '', 'combined_title' => '']), $trainerActor
));
$expectMissingPurpose(fn() => $bookingService->editOwnText(
    $vehicle['occurrence_id'], array_replace($change, ['structured_text' => '0', 'combined_title' => $teamName]), $trainerActor
));
$expectMissingPurpose(fn() => $bookingService->editOccurrence(
    $vehicle['occurrence_id'], array_replace($vehicleData, ['title' => '', 'scope' => 'one']), $managerActor
));
$bookingService->requestConfirmedChange($vehicle['occurrence_id'], $change, $trainerActor);
$changedVehicle = $bookingService->editableOccurrence($vehicle['occurrence_id'], $trainerActor);
if ($changedVehicle['team_name'] !== $teamName || $changedVehicle['title'] !== 'Aktualisierte Fahrt') {
    throw new RuntimeException('Vehicle description changes must retain the selected team.');
}
$withoutTeam = $bookingService->create(array_replace($vehicleData, [
    'team_id' => '', 'title' => 'Fahrt ohne Mannschaft',
]), $managerActor);
$noTeamDetails = $bookingService->editableOccurrence($withoutTeam['occurrence_id'], $managerActor);
if ($noTeamDetails['team_name'] !== null || $noTeamDetails['title'] !== 'Fahrt ohne Mannschaft') {
    throw new RuntimeException('Managers must be able to book a vehicle with just a description.');
}
$bookingService->editOccurrence($vehicle['occurrence_id'], array_replace($vehicleData, [
    'title' => 'Neue Fahrt', 'scope' => 'one',
]), $managerActor);
$beforeVehicleDigest = count($mailer->messages);
$sendNow();
$vehicleMessages = array_slice($mailer->messages, $beforeVehicleDigest);
$vehicleHtml = implode("\n", array_column($vehicleMessages, 'html'));
$vehicleText = implode("\n", array_column($vehicleMessages, 'text'));
if (!str_contains($vehicleHtml, 'Kategorie</td><td style="padding:2px 0;font-size:16px;font-weight:bold">Fahrzeugbuchung / ' . $teamName)
    || !str_contains($vehicleHtml, 'Fahrtzweck</td><td')
    || !str_contains($vehicleHtml, 'Fahrt zum Spiel')
    || !str_contains($vehicleHtml, 'Änderungen</td><td')
    || !str_contains($vehicleText, 'Fahrtzweck: Neue Fahrt')
    || !str_contains($vehicleText, 'Fahrtzweck: Aktualisierte Fahrt → Neue Fahrt')
    || str_contains($vehicleText, "Bisher:\n")) {
    throw new RuntimeException('Changed-booking emails must clearly identify the changed vehicle details.');
}
$accountMailer = new FakeNotificationMailer();
$accountUsers = new UserService($pdo, $accountMailer, $config);
$accountUsers->invite("invited-{$trainerSuffix}@example.test", "invited-{$trainerSuffix}", '<Trainer>', 'trainer', '', [$teamId], false);
$accountUsers->createWithoutEmail("offline-{$trainerSuffix}", 'Offline Trainer', 'trainer',
    'Sicheres-Testpasswort-123', 'Sicheres-Testpasswort-123', '', [$teamId], false);
$createdAccounts = $pdo->prepare(
    "SELECT username, email, status, booking_notifications_enabled FROM users WHERE username IN (?, ?) ORDER BY username"
);
$createdAccounts->execute(["invited-{$trainerSuffix}", "offline-{$trainerSuffix}"]);
$accounts = $createdAccounts->fetchAll(PDO::FETCH_ASSOC);
if (count($accounts) !== 2 || (int) $accounts[0]['booking_notifications_enabled'] !== 0
    || $accounts[0]['status'] !== 'invited' || (int) $accounts[1]['booking_notifications_enabled'] !== 0
    || $accounts[1]['status'] !== 'active' || $accounts[1]['email'] !== null) {
    throw new RuntimeException('Both creation methods must save the booking notification preference and their fixed status.');
}
$inviteMail = $accountMailer->messages[0];
if (!str_contains($inviteMail['html'], 'Hallo &lt;Trainer&gt;')
    || !str_contains($inviteMail['html'], 'font-size:14px;line-height:1.4')
    || !str_contains($inviteMail['html'], 'Konto einrichten</a>')
    || !str_contains($inviteMail['text'], '5 Tage gültig')) {
    throw new RuntimeException('Invitations must use the shared layout and retain their information.');
}
$accountUsers->requestPasswordReset($recipient['email']);
$resetMail = $accountMailer->messages[1];
if (!str_contains($resetMail['html'], 'font-size:14px;line-height:1.4')
    || !str_contains($resetMail['html'], 'Passwort zurücksetzen</a>')
    || !str_contains($resetMail['html'], 'kannst du diese E-Mail ignorieren')
    || !str_contains($resetMail['text'], 'einmal verwendbar')) {
    throw new RuntimeException('Password reset messages must use the shared layout and retain their safety instructions.');
}
$pdo->prepare(
    "INSERT INTO users (username, email, name, role, status) VALUES (?, ?, 'Admin', 'admin', 'active')"
)->execute(["admin-{$trainerSuffix}", "admin-{$trainerSuffix}@example.test"]);
$accountUsers->register("registration-{$trainerSuffix}@example.test", "registration-{$trainerSuffix}", '<Antrag>');
$registrationMail = $accountMailer->messages[2];
if (!str_contains($registrationMail['html'], '&lt;Antrag&gt;')
    || !str_contains($registrationMail['html'], 'font-size:14px;line-height:1.4')
    || !str_contains($registrationMail['html'], 'Registrierungen bearbeiten</a>')
    || !str_contains($registrationMail['text'], '5 Tage gültig')) {
    throw new RuntimeException('Registration messages must use the shared layout and retain their details.');
}
$requestId = (int) $pdo->query("SELECT id FROM registration_requests WHERE username = " . $pdo->quote("registration-{$trainerSuffix}"))->fetchColumn();
$accountUsers->rejectRegistration($requestId);
$rejectionMail = $accountMailer->messages[3];
if (!str_contains($rejectionMail['html'], 'padding:16px;margin:0 0 14px;background:#f5f4f2')
    || !str_contains($rejectionMail['html'], 'deine Registrierungsanfrage wurde leider abgelehnt')
    || !str_contains($rejectionMail['text'], 'Verwalter oder Admin')) {
    throw new RuntimeException('Registration rejections must use the shared layout and retain their wording.');
}
$beforeLegacy = count($mailer->messages);
$service->notify(
    $recipient, 'Alte Spielanfrage', 'Alte Spielanfrage', 'pitch',
    BookingNotificationService::matchRequestBody('Spiel / Alt', [['Gegner', '<Alt>']]),
    $future(1)
);
$service->processScheduled();
$legacyMail = $mailer->messages[$beforeLegacy];
if (!str_contains($legacyMail['html'], 'Kategorie</td><td style="padding:2px 0;font-size:16px;font-weight:bold">Spiel / Alt')
    || !str_contains($legacyMail['html'], '&lt;Alt&gt;')
    || !str_contains($legacyMail['text'], 'Gegner: <Alt>')) {
    throw new RuntimeException('Queued match notifications must remain readable after the layout change.');
}
$digestIntro = 'hier ist eine Übersicht über neue und geänderte Termine:';
$creationIntro = 'Ein Termin wurde für deine Mannschaft angelegt.';
$specialRecipient = $recipient;
$specialRecipient['name'] = '<Trainer>';
$creationBody = BookingNotificationService::noticeBody($creationIntro, [
    ['Kategorie', 'Training / U12'], ['Hinweis', $creationIntro],
]);
$beforeUrgentCreation = count($mailer->messages);
$service->notify($specialRecipient, 'Neuer Termin angelegt', 'Neuer Termin angelegt', 'pitch', $creationBody, $future(1));
$service->processScheduled();
$urgentCreation = $mailer->messages[$beforeUrgentCreation];
if (!str_contains($urgentCreation['text'], "Hallo <Trainer>,\n\n" . $creationIntro)
    || str_contains($urgentCreation['text'], $digestIntro)
    || !str_contains($urgentCreation['html'], '<p style="margin:0 0 10px">' . $creationIntro . '</p>')) {
    throw new RuntimeException('Urgent booking messages must retain their original introduction.');
}
$service->notify($specialRecipient, 'Neuer Termin angelegt', 'Neuer Termin angelegt', 'pitch', $creationBody, $future(72));
$service->notify($specialRecipient, 'Buchung geändert', 'Buchung geändert', 'pitch',
    BookingNotificationService::noticeBody('Die Buchung wurde geändert.', [['Kategorie', 'Spiel / U12']]), $future(72));
$service->notify($specialRecipient, 'Neuer Termin angelegt', 'Neuer Termin angelegt', 'pitch',
    $creationIntro . "\n\nKategorie: Alt", $future(72));
$beforeGroupedDigest = count($mailer->messages);
$sendNow();
$groupedDigest = $mailer->messages[$beforeGroupedDigest];
if (!str_contains($groupedDigest['text'], "Hallo <Trainer>,\n\n" . $digestIntro . "\n\n")
    || !str_contains($groupedDigest['html'], 'Hallo &lt;Trainer&gt;,</p><p style="font-size:16px;margin:0 0 20px">' . $digestIntro . '</p>')
    || str_contains($groupedDigest['html'], '<p style="margin:0 0 10px">' . $creationIntro . '</p>')
    || !str_contains($groupedDigest['html'], 'Hinweis</td><td style="padding:2px 0">' . $creationIntro . '</td>')
    || !str_contains($groupedDigest['text'], 'Kategorie: Alt')
    || !str_contains($groupedDigest['text'], 'Die Buchung wurde geändert.')) {
    throw new RuntimeException('Grouped digests must use the shared greeting and omit only the redundant creation introduction.');
}
$service->notify($specialRecipient, 'Neuer Termin angelegt', 'Neuer Termin angelegt', 'pitch', $creationBody, $future(72));
$beforeSingleDigest = count($mailer->messages);
$sendNow();
$singleDigest = $mailer->messages[$beforeSingleDigest];
if (!str_contains($singleDigest['text'], $digestIntro . "\n\nKategorie: Training / U12")
    || str_contains($singleDigest['html'], '<p style="margin:0 0 10px">' . $creationIntro . '</p>')) {
    throw new RuntimeException('Single-entry digests must use the same greeting without a redundant introduction.');
}
$insertTrainer->execute([
    'email' => "scheduled-{$trainerSuffix}@example.test",
    'username' => "scheduled-{$trainerSuffix}",
    'name' => 'Trainer',
]);
$scheduledRecipient = [
    'id' => (int) $pdo->lastInsertId(),
    'email' => "scheduled-{$trainerSuffix}@example.test",
    'name' => 'Trainer',
];
$service->notify($scheduledRecipient, 'Neuer Termin angelegt', 'Neuer Termin angelegt', 'pitch', $creationBody, $future(72));
$pdo->prepare("UPDATE booking_notifications SET digest_at = :due WHERE recipient_id = :recipient AND status = 'pending'")
    ->execute(['due' => $future(-1), 'recipient' => $scheduledRecipient['id']]);
$beforeScheduledDigest = count($mailer->messages);
$service->processScheduled();
$scheduledDigest = $mailer->messages[$beforeScheduledDigest];
if (!str_contains($scheduledDigest['text'], "Hallo Trainer,\n\n" . $digestIntro . "\n\nKategorie: Training / U12")
    || str_contains($scheduledDigest['html'], '<p style="margin:0 0 10px">' . $creationIntro . '</p>')) {
    throw new RuntimeException('Scheduled digests must use the shared greeting and omit the creation introduction.');
}
$tokenBefore = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM booking_access_tokens')->fetchColumn();
$service->notify($recipient, 'Neue Änderungsanfrage', 'Neue Änderungsanfrage', 'pitch',
    'Änderungsanfrage', $future(1), $created['occurrence_id'], true);
$service->processScheduled();
$targetQuery = $pdo->prepare(
    'SELECT target_occurrence_id FROM booking_access_tokens WHERE id > ? AND user_id = ? ORDER BY id DESC LIMIT 1'
);
$targetQuery->execute([$tokenBefore, $recipient['id']]);
$changeLink = $targetQuery->fetch(PDO::FETCH_ASSOC);
if ($changeLink === false || $changeLink['target_occurrence_id'] !== null) {
    throw new RuntimeException('Change-request links must continue to open the request dashboard.');
}
$decidedRequests = [];
foreach ([
    ['training', 'pitch', $resourceId, 'approved'],
    ['bus', 'bus', $vehicleId, 'rejected'],
] as $index => [$type, $mode, $resource, $decision]) {
    $when = $start->modify('+' . (90 + $index) . ' days');
    $request = $bookingService->create([
        'event_type' => $type, 'resource_mode' => $mode, 'resource_ids' => [$resource],
        'team_id' => (string) $teamId, 'title' => 'Linkziel ' . $decision,
        'starts_at' => $when->format('Y-m-d\TH:i'),
        'ends_at' => $when->modify('+90 minutes')->format('Y-m-d\TH:i'),
        'frequency' => 'none',
    ], ['id' => $trainerId, 'role' => 'trainer']);
    $assignmentIds = $bookingService->pendingSeriesAssignmentIds(
        $request['occurrence_id'], ['id' => $recipient['id'], 'role' => 'manager']
    );
    if ($decision === 'approved') {
        $bookingService->approve($assignmentIds, ['id' => $recipient['id'], 'role' => 'manager']);
    } else {
        $bookingService->reject($assignmentIds, ['id' => $recipient['id'], 'role' => 'manager'], 'Test');
    }
    $decidedRequests[$decision] = $request;
}
$beforeDecisionDigest = count($mailer->messages);
$sendNow();
$decisionMails = array_values(array_filter(
    array_slice($mailer->messages, $beforeDecisionDigest),
    static fn(array $message): bool => $message['recipient'] === "trainer-{$trainerSuffix}@example.test"
));
if (count($decisionMails) !== 1 || preg_match_all(
    '/[?&]page=booking-access&token=([a-f0-9]{64})/', $decisionMails[0]['text'], $links
) !== 2) {
    throw new RuntimeException('The trainer digest must contain both decision links.');
}
$tokenTarget = $pdo->prepare('SELECT target_occurrence_id FROM booking_access_tokens WHERE token_hash = ?');
$linkedOccurrences = [];
foreach ($links[1] as $token) {
    $tokenTarget->execute([App\Security::tokenHash($token)]);
    $linkedOccurrences[] = (int) $tokenTarget->fetchColumn();
}
sort($linkedOccurrences);
$expectedOccurrences = array_map(static fn(array $request): int => (int) $request['occurrence_id'], $decidedRequests);
sort($expectedOccurrences);
if ($linkedOccurrences !== $expectedOccurrences) {
    throw new RuntimeException('Approval and rejection links must target their own decided request occurrences.');
}
$trainerActor = ['id' => $trainerId, 'role' => 'trainer'];
$foreignTrainer = ['id' => $scheduledRecipient['id'], 'role' => 'trainer'];
foreach ($decidedRequests as $decision => $request) {
    $id = (int) $request['occurrence_id'];
    $linkDetails = $bookingService->requestLinkDetails($id, $trainerActor);
    if ($linkDetails === null || $linkDetails['status'] !== ($decision === 'approved' ? 'confirmed' : 'rejected')
        || $bookingService->requestLinkDetails($id, $foreignTrainer) !== null) {
        throw new RuntimeException('Decision links must expose the correct request only to an authorized trainer.');
    }
    $page = $bookingService->requestPageForOccurrence($id, $trainerActor, true, 1);
    $listing = $bookingService->requests($trainerActor, true, $page ?? 1, 1, $id);
    if ($page === null || !in_array((string) $id, explode(',', (string) ($listing['items'][0]['occurrence_ids'] ?? '')), true)) {
        throw new RuntimeException('The decided request must be present on its linked overview page.');
    }
}
$rejectedId = (int) $decidedRequests['rejected']['occurrence_id'];
$rangeStart = $start->modify('+91 days -1 day')->format(DATE_ATOM);
$rangeEnd = $start->modify('+91 days +1 day')->format(DATE_ATOM);
$normalEvents = $bookingService->events($rangeStart, $rangeEnd, 'bus', false, true, $trainerActor, true);
$focusedEvents = $bookingService->events($rangeStart, $rangeEnd, 'bus', false, true, $trainerActor, true, $rejectedId);
if (array_filter($normalEvents, static fn(array $event): bool => $event['occurrence_id'] === $rejectedId)
    || !array_filter($focusedEvents, static fn(array $event): bool =>
        $event['occurrence_id'] === $rejectedId && $event['status'] === 'rejected'
    )) {
    throw new RuntimeException('A rejected request must appear only as an explicitly focused calendar item.');
}
try {
    $bookingService->events($rangeStart, $rangeEnd, 'bus', false, true, $foreignTrainer, true, $rejectedId);
    throw new RuntimeException('A different trainer must not focus the rejected request.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() !== 'Die Buchungsanfrage wurde nicht gefunden.') {
        throw $exception;
    }
}
$oldStart = (new DateTimeImmutable('-4 months', $zone))->setTime(16, 0);
$pdo->prepare('UPDATE booking_occurrences SET starts_at = ?, ends_at = ? WHERE id = ?')->execute([
    App\Recurrence::toDatabase($oldStart), App\Recurrence::toDatabase($oldStart->modify('+90 minutes')),
    $decidedRequests['approved']['occurrence_id'],
]);
$oldId = (int) $decidedRequests['approved']['occurrence_id'];
$oldPage = $bookingService->requestPageForOccurrence($oldId, $trainerActor, true, 1);
$oldListing = $bookingService->requests($trainerActor, true, $oldPage ?? 1, 1, $oldId);
if ($oldPage === null || !in_array((string) $oldId, explode(',', (string) ($oldListing['items'][0]['occurrence_ids'] ?? '')), true)) {
    throw new RuntimeException('An explicitly linked older request must remain visible despite the normal cutoff.');
}
$socket = stream_socket_server('tcp://127.0.0.1:0', $socketError, $socketMessage);
if ($socket === false) {
    throw new RuntimeException('Could not reserve a local test port.');
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$log = tmpfile();
$server = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/decision-links-router.php'],
    [['pipe', 'r'], $log, $log], $serverPipes);
if (!is_resource($server)) {
    throw new RuntimeException('Could not start the local link test server.');
}
fclose($serverPipes[0]);
try {
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $probe = @stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 0.1);
        if ($probe !== false) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        throw new RuntimeException('The local link test server did not start.');
    }
    $httpGet = static function (string $path, string $cookie = '') use ($address): array {
        $context = stream_context_create(['http' => [
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5,
            'header' => $cookie === '' ? '' : 'Cookie: ' . $cookie . "\r\n",
        ]]);
        $body = file_get_contents('http://' . $address . $path, false, $context);
        if ($body === false) {
            throw new RuntimeException('The local link test request failed.');
        }
        return [$body, $http_response_header];
    };
    foreach ($links[1] as $token) {
        $tokenTarget->execute([App\Security::tokenHash($token)]);
        $id = (int) $tokenTarget->fetchColumn();
        [, $headers] = $httpGet('/?page=booking-access&token=' . $token);
        $location = '';
        $cookie = '';
        foreach ($headers as $header) {
            if (str_starts_with(strtolower($header), 'location: ')) {
                $location = trim(substr($header, 10));
            } elseif (preg_match('/^Set-Cookie:\s*([^;]+)/i', $header, $match)) {
                $cookie = $match[1];
            }
        }
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        if (!str_contains($headers[0], '303') || ($query['requests'] ?? '') !== 'all'
            || (int) ($query['request_id'] ?? 0) !== $id || $cookie === '') {
            throw new RuntimeException('A decision link must select the correct page and include completed requests: '
                . $headers[0] . ', redirect=' . preg_replace('/token=[^&]+/', 'token=<REDACTED>', $location)
                . ', cookie=' . ($cookie === '' ? 'missing' : 'set') . '.');
        }
        [$dashboard] = $httpGet($location, $cookie);
        if (!str_contains($dashboard, 'data-occurrence-ids="' . $id . '"')) {
            throw new RuntimeException('The decision link must render its request in the overview.');
        }
        [$details] = $httpGet('/?api=booking-link-details&occurrence_id=' . $id, $cookie);
        $details = json_decode($details, true, 512, JSON_THROW_ON_ERROR);
        if (($details['request']['occurrence_id'] ?? null) !== $id) {
            throw new RuntimeException('The link details endpoint must accept the request owner.');
        }
    }
    $insertUser->execute([
        'email' => "push-settings-{$suffix}@example.test",
        'username' => "push-settings-{$suffix}",
        'name' => 'Push Settings Tester',
    ]);
    $pushUserId = (int) $pdo->lastInsertId();
    $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([
        password_hash('Test password 1234!', PASSWORD_DEFAULT), $pushUserId,
    ]);
    $pdo->prepare('INSERT INTO beta_users (user_id) VALUES (?)')->execute([$pushUserId]);
    $token = (new App\AuthService($pdo))->createBookingAccessToken($pushUserId);
    [, $headers] = $httpGet('/?page=booking-access&token=' . $token);
    $cookie = '';
    foreach ($headers as $header) {
        if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $header, $match)) {
            $cookie = $match[1];
        }
    }
    if ($cookie === '') {
        throw new RuntimeException('The push settings test must obtain an authenticated session.');
    }
    [$page] = $httpGet('/', $cookie);
    if (!preg_match('/<meta name="csrf-token" content="([^"]+)">/', $page, $csrfMatch)) {
        throw new RuntimeException('The push settings test must obtain a CSRF token.');
    }
    $postSettings = static function (array $values) use ($address, $cookie, $csrfMatch): array {
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5,
            'header' => "Cookie: {$cookie}\r\nContent-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query(['_csrf' => $csrfMatch[1]] + $values),
        ]]);
        $body = file_get_contents('http://' . $address . '/?action=push-settings-update', false, $context);
        if ($body === false) {
            throw new RuntimeException('The push settings request failed.');
        }
        return $http_response_header;
    };
    $preference = $pdo->prepare('SELECT enabled FROM push_preferences WHERE user_id = ?');
    foreach ([false, true] as $enabled) {
        $headers = $postSettings($enabled ? ['push_notifications_enabled' => '1'] : []);
        $preference->execute([$pushUserId]);
        if (!str_contains($headers[0], '303') || (int) $preference->fetchColumn() !== (int) $enabled) {
            throw new RuntimeException('A beta user must be able to save push settings independently.');
        }
    }
    $pdo->prepare('DELETE FROM beta_users WHERE user_id = ?')->execute([$pushUserId]);
    $postSettings([]);
    $preference->execute([$pushUserId]);
    [$page] = $httpGet('/', $cookie);
    if ((int) $preference->fetchColumn() !== 1 || !str_contains($page, 'nur für Beta-Benutzer verfügbar')) {
        throw new RuntimeException('A non-beta user must not save push settings.');
    }
    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$pushUserId]);
} finally {
    proc_terminate($server);
    proc_close($server);
    fclose($log);
}
foreach ($decidedRequests as $request) {
    $pdo->prepare('DELETE FROM booking_groups WHERE id = ?')->execute([$request['group_id']]);
}

$mixedStart = (new DateTimeImmutable('now', $zone))->modify('-2 days -1 hour');
$mixedInput = [
    'event_type' => 'training', 'resource_mode' => 'pitch', 'resource_ids' => [$resourceId],
    'team_id' => (string) $teamId, 'title' => 'Gemischte Serie',
    'starts_at' => $mixedStart->format('Y-m-d\TH:i'),
    'ends_at' => $mixedStart->modify('+30 minutes')->format('Y-m-d\TH:i'),
    'frequency' => 'daily', 'interval' => 1, 'limit_type' => 'count', 'count' => 5,
];
$managerActor = ['id' => $recipient['id'], 'role' => 'manager'];
$mixedBooking = $bookingService->create($mixedInput, $managerActor);
$mixedRequest = $bookingService->create($mixedInput, $trainerActor);
$seriesNotice = $pdo->prepare(
    "SELECT n.body, o.starts_at FROM booking_notifications n
     JOIN booking_occurrences o ON o.id = n.target_occurrence_id
     WHERE o.group_id = ? AND n.recipient_id = ? AND n.status = 'pending' ORDER BY n.id DESC LIMIT 1"
);
foreach ([[$mixedBooking, $trainerId], [$mixedRequest, $recipient['id']]] as [$series, $receiver]) {
    $seriesNotice->execute([$series['group_id'], $receiver]);
    $notice = $seriesNotice->fetch(PDO::FETCH_ASSOC);
    if ($notice === false || $notice['starts_at'] <= gmdate('Y-m-d H:i:s')
        || !str_contains($notice['body'], 'Betroffene Termine","2"')
        || str_contains($notice['body'], $mixedStart->format('d.m.Y'))) {
        throw new RuntimeException('Creation notices for mixed series must include only future occurrences.');
    }
}
$seriesBeforeEdit = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM booking_notifications')->fetchColumn();
$bookingService->editOccurrence($mixedBooking['occurrence_id'], array_replace($mixedInput, [
    'title' => 'Gemischte Serie geändert', 'scope' => 'all',
]), $managerActor);
$changedSeriesNotice = $pdo->prepare(
    "SELECT n.body, o.starts_at FROM booking_notifications n
     JOIN booking_occurrences o ON o.id = n.target_occurrence_id
     WHERE n.id > ? AND o.group_id = ? AND n.recipient_id = ? AND n.heading = 'Buchung geändert'"
);
$changedSeriesNotice->execute([$seriesBeforeEdit, $mixedBooking['group_id'], $trainerId]);
$notice = $changedSeriesNotice->fetch(PDO::FETCH_ASSOC);
if ($notice === false || $notice['starts_at'] <= gmdate('Y-m-d H:i:s')
    || !str_contains($notice['body'], 'Betroffene Termine","2"')
    || str_contains($notice['body'], $mixedStart->format('d.m.Y'))) {
    throw new RuntimeException('Changes to mixed series must describe only future occurrences.');
}
$assignments = $bookingService->pendingSeriesAssignmentIds($mixedRequest['occurrence_id'], $managerActor);
$bookingService->approve($assignments, $managerActor);
$seriesNotice->execute([$mixedRequest['group_id'], $trainerId]);
$notice = $seriesNotice->fetch(PDO::FETCH_ASSOC);
if ($notice === false || $notice['starts_at'] <= gmdate('Y-m-d H:i:s')
    || !str_contains($notice['body'], 'Betroffene Termine","2"')) {
    throw new RuntimeException('Decisions on mixed series must include only future occurrences.');
}
$pastInput = array_replace($mixedInput, ['frequency' => 'none']);
$pastCount = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM booking_notifications')->fetchColumn();
$pastBooking = $bookingService->create($pastInput, $managerActor);
$pastRequest = $bookingService->create($pastInput, $trainerActor);
$pastVehicleInput = array_replace($pastInput, [
    'event_type' => 'bus', 'resource_mode' => 'bus', 'resource_ids' => [$vehicleId], 'title' => 'Vergangene Fahrt',
]);
$pastVehicle = $bookingService->create($pastVehicleInput, $managerActor);
$pastVehicleRequest = $bookingService->create($pastVehicleInput, $trainerActor);
$bookingService->editOccurrence($pastBooking['occurrence_id'], array_replace($pastInput, [
    'title' => 'Vergangener Termin geändert', 'scope' => 'one',
]), $managerActor);
$bookingService->editOccurrence($pastVehicle['occurrence_id'], array_replace($pastVehicleInput, [
    'title' => 'Vergangene Fahrt geändert', 'scope' => 'one',
]), $managerActor);
$pastAssignments = $bookingService->pendingSeriesAssignmentIds($pastRequest['occurrence_id'], $managerActor);
$bookingService->reject($pastAssignments, $managerActor, 'Test');
$pastVehicleAssignments = $bookingService->pendingSeriesAssignmentIds($pastVehicleRequest['occurrence_id'], $managerActor);
$bookingService->reject($pastVehicleAssignments, $managerActor, 'Test');
if ((int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM booking_notifications')->fetchColumn() !== $pastCount) {
    throw new RuntimeException('Past bookings and requests must not create notifications.');
}
$upcoming = (new DateTimeImmutable('now', $zone))->modify('+3 hours');
$movedInput = array_replace($pastInput, [
    'starts_at' => $upcoming->format('Y-m-d\TH:i'),
    'ends_at' => $upcoming->modify('+30 minutes')->format('Y-m-d\TH:i'),
]);
$movedBooking = $bookingService->create($movedInput, $managerActor);
$pendingMoved = $pdo->prepare(
    "SELECT id FROM booking_notifications WHERE target_occurrence_id = ? AND recipient_id = ? AND status = 'pending'"
);
$pendingMoved->execute([$movedBooking['occurrence_id'], $trainerId]);
$movedNoticeId = (int) $pendingMoved->fetchColumn();
$bookingService->editOccurrence($movedBooking['occurrence_id'], array_replace($pastInput, ['scope' => 'one']), $managerActor);
$service->processScheduled();
if ($movedNoticeId === 0 || $pdo->query("SELECT status FROM booking_notifications WHERE id = $movedNoticeId")->fetchColumn() !== 'cancelled') {
    throw new RuntimeException('Queued notifications must be cancelled if the event is moved into the past.');
}
foreach ([$mixedBooking, $mixedRequest, $pastBooking, $pastRequest, $pastVehicle, $pastVehicleRequest, $movedBooking] as $series) {
    $pdo->prepare('DELETE FROM booking_groups WHERE id = ?')->execute([$series['group_id']]);
}

$slotNow = new DateTimeImmutable('now', $zone);
$firstSlot = $slotNow->modify('-2 minutes')->setTime((int) $slotNow->modify('-2 minutes')->format('H'), (int) $slotNow->modify('-2 minutes')->format('i'));
$secondSlot = $slotNow->modify('-1 minute')->setTime((int) $slotNow->modify('-1 minute')->format('H'), (int) $slotNow->modify('-1 minute')->format('i'));
$settings = new App\FunctionalSettings($pdo);
$settings->save('notifications', [
    'digest_time' => $firstSlot->format('H:i') . ', ' . $secondSlot->format('H:i'),
    'urgency_hours' => 48, 'retention_days' => 180,
]);
$slotMailer = new FakeNotificationMailer();
$slotService = new BookingNotificationService($pdo, $slotMailer, $config);
$slotService->notify($scheduledRecipient, 'Zweiter Sammelzeitpunkt', 'Zweiter Sammelzeitpunkt', 'pitch', 'Test', $future(100));
$pdo->prepare("UPDATE booking_notifications SET digest_at = ? WHERE recipient_id = ? AND status = 'pending'")
    ->execute([$firstSlot->format('Y-m-d H:i:s'), $scheduledRecipient['id']]);
$pdo->prepare(
    "INSERT INTO booking_notification_digest_runs (recipient_id, digest_date, status, next_attempt_at, sent_at)
     VALUES (?, ?, 'sent', ?, ?) ON DUPLICATE KEY UPDATE status = 'sent', sent_at = VALUES(sent_at)"
)->execute([
    $scheduledRecipient['id'], $slotNow->format('Y-m-d'), $slotNow->format('Y-m-d H:i:s'),
    $firstSlot->modify('+30 seconds')->format('Y-m-d H:i:s'),
]);
$slotService->processScheduled();
$slotMessages = static fn(): array => array_values(array_filter(
    $slotMailer->messages,
    static fn(array $message): bool => $message['recipient'] === $scheduledRecipient['email']
));
if (count($slotMessages()) !== 1) {
    throw new RuntimeException('A second configured digest slot must allow another automatic delivery.');
}
$slotService->notify($scheduledRecipient, 'Gleicher Sammelzeitpunkt', 'Gleicher Sammelzeitpunkt', 'pitch', 'Test', $future(100));
$pdo->prepare("UPDATE booking_notifications SET digest_at = ? WHERE recipient_id = ? AND status = 'pending'")
    ->execute([$secondSlot->format('Y-m-d H:i:s'), $scheduledRecipient['id']]);
$slotService->processScheduled();
if (count($slotMessages()) !== 1) {
    throw new RuntimeException('Repeated scheduler runs must not send another digest in the same slot.');
}
$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$scheduledRecipient['id']]);
$pdo->prepare('DELETE FROM booking_groups WHERE id IN (:vehicle, :without_team)')
    ->execute(['vehicle' => $vehicle['group_id'], 'without_team' => $withoutTeam['group_id']]);
$pdo->prepare('DELETE FROM resources WHERE id = :id')->execute(['id' => $vehicleId]);
$pdo->prepare('DELETE FROM booking_groups WHERE id = :id')->execute(['id' => $created['group_id']]);
$pdo->prepare('DELETE FROM resources WHERE id = :id')->execute(['id' => $resourceId]);
$pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $trainerId]);
$pdo->prepare('DELETE FROM teams WHERE id = :id')->execute(['id' => $teamId]);

$cleanup = $pdo->prepare('DELETE FROM users WHERE id = :id');
$cleanup->execute(['id' => $recipient['id']]);

echo "Booking notification checks passed.\n";
