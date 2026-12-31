<?php
declare(strict_types=1);

use App\Config;
use App\Database;
use App\DatabaseSetup;
use App\FunctionalSettings;
use App\MailSender;
use App\Mailer;
use App\BookingService;
use App\BookingNotificationService;
use App\SpielplusNotificationService;
use App\Views;

require getcwd() . '/www/vendor/autoload.php';

$config = Config::fromEnvironment('/dev/null', '/dev/null');
if (!preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME'))) {
    throw new RuntimeException('Run this test only against a dedicated vflbuchung_test_* database.');
}

final class FakeSpielplusMailer implements MailSender
{
    public array $messages = [];

    public function send(string $recipient, string $subject, string $html, string $text): void
    {
        $this->messages[] = compact('recipient', 'subject', 'html', 'text');
    }
}

$pdo = Database::connect($config);
(new DatabaseSetup($pdo))->initialize(false);
$settings = new FunctionalSettings($pdo);
$originalSettings = $settings->get('booking');
$suffix = bin2hex(random_bytes(5));
$recipient = "spielplus-{$suffix}@example.test";
$updatedSettings = array_replace($originalSettings, [
    'spielplus_contact_name' => 'SpielPlus Test',
    'spielplus_contact_email' => $recipient,
]);
$settings->save('booking', $updatedSettings);
$service = new SpielplusNotificationService($pdo, $mailer = new FakeSpielplusMailer());

try {
    $match = [
        'event_type' => 'match',
        'team_name' => 'U12',
        'resource_names' => 'Platz 1, Platz 2',
        'opponent' => 'FC Beispiel',
        'game_start_time' => '10:30:00',
        'starts_at' => '2031-06-07 07:00:00',
    ];
    if (!$service->enqueue($match, false) || !$service->enqueue(array_replace($match, [
        'opponent' => 'TSV Beispiel',
        'game_start_time' => '11:30:00',
    ]), true)) {
        throw new RuntimeException('Configured SpielPlus contact must receive queued matches.');
    }
    if ($mailer->messages !== []) {
        throw new RuntimeException('Queueing SpielPlus matches must not send email immediately.');
    }

    $due = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))
        ->modify('-1 minute')->format('Y-m-d H:i:s');
    $pdo->prepare(
        'UPDATE spielplus_notifications SET digest_at = :digest_due, next_attempt_at = :attempt_due
         WHERE recipient_email = :email'
    )->execute(['digest_due' => $due, 'attempt_due' => $due, 'email' => $recipient]);
    $result = $service->processScheduled();
    if ($result['sent_recipients'] !== 1 || $result['sent_notifications'] !== 2
        || count($mailer->messages) !== 1
        || !str_contains($mailer->messages[0]['text'], 'FC Beispiel')
        || !str_contains($mailer->messages[0]['text'], 'Platz/Plätze: Platz 1, Platz 2')
        || !str_contains($mailer->messages[0]['text'], 'Datum: 07.06.2031')
        || !str_contains($mailer->messages[0]['text'], 'Offiziellen Schiedsrichter ansetzen: Ja')) {
        throw new RuntimeException('Due SpielPlus matches must be bundled into one email with the referee choice.');
    }

    $pdo->prepare(
        "INSERT INTO users (email, username, name, role, status)
         VALUES (NULL, :username, :name, :role, 'active')"
    )->execute(['username' => "spielplus-manager-{$suffix}", 'name' => 'Manager', 'role' => 'manager']);
    $manager = ['id' => (int) $pdo->lastInsertId(), 'role' => 'manager'];
    $pdo->prepare(
        "INSERT INTO users (email, username, name, role, status)
         VALUES (NULL, :username, :name, :role, 'active')"
    )->execute(['username' => "spielplus-trainer-{$suffix}", 'name' => 'Trainer', 'role' => 'trainer']);
    $trainer = ['id' => (int) $pdo->lastInsertId(), 'role' => 'trainer'];
    $pdo->prepare(
        'INSERT INTO teams (name, spielplus_matches, official_referee) VALUES (:name, 1, 1)'
    )->execute(['name' => 'SpielPlus U12']);
    $teamId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO user_teams (user_id, team_id) VALUES (:user_id, :team_id)')
        ->execute(['user_id' => $trainer['id'], 'team_id' => $teamId]);
    $pitchId = (int) $pdo->query(
        "SELECT r.id FROM resources r JOIN resource_categories c ON c.id = r.category_id
         WHERE c.code = 'pitch' ORDER BY r.id LIMIT 1"
    )->fetchColumn();
    if ($pitchId <= 0) {
        throw new RuntimeException('The isolated database must contain a pitch resource.');
    }
    $pitchNameQuery = $pdo->prepare('SELECT name FROM resources WHERE id = :id');
    $pitchNameQuery->execute(['id' => $pitchId]);
    $pitchName = (string) $pitchNameQuery->fetchColumn();

    $bookingService = new BookingService($pdo, new Mailer($config), $config);
    $bookingData = [
        'event_type' => 'match',
        'resource_mode' => 'pitch',
        'resource_ids' => [$pitchId],
        'title' => 'U12-Spiel',
        'team_name' => 'SpielPlus U12',
        'opponent' => 'FC Integration',
        'game_start_time' => '10:30',
        'starts_at' => '2031-06-07T09:00',
        'ends_at' => '2031-06-07T11:00',
        'frequency' => 'none',
        'spielplus_create' => '1',
        'official_referee' => '1',
    ];
    $created = $bookingService->create($bookingData, $manager);
    $pendingCount = $pdo->prepare(
        "SELECT COUNT(*) FROM spielplus_notifications
         WHERE recipient_email = :email AND status = 'pending'"
    );
    $pendingCount->execute(['email' => $recipient]);
    if ((int) $pendingCount->fetchColumn() !== 1) {
        throw new RuntimeException('Saving a manager-created match must queue its SpielPlus email.');
    }
    $queuedResourceNames = $pdo->prepare(
        'SELECT resource_names FROM spielplus_notifications WHERE occurrence_id = :occurrence_id AND status = \'pending\''
    );
    $queuedResourceNames->execute(['occurrence_id' => $created['occurrence_id']]);
    if ($queuedResourceNames->fetchColumn() !== $pitchName) {
        throw new RuntimeException('SpielPlus notifications must include the assigned pitch name.');
    }

    $bookingService->editOccurrence($created['occurrence_id'], array_replace($bookingData, [
        'opponent' => 'TSV Changed',
        'official_referee' => '0',
    ]), $manager);
    $pendingCount->execute(['email' => $recipient]);
    $trackedMatch = $pdo->prepare(
        "SELECT message_type, opponent FROM spielplus_notifications
         WHERE recipient_email = :email AND occurrence_id = :occurrence_id AND status = 'pending'"
    );
    $trackedMatch->execute([
        'email' => $recipient,
        'occurrence_id' => $created['occurrence_id'],
    ]);
    $trackedMatchRow = $trackedMatch->fetch(PDO::FETCH_ASSOC);
    if ((int) $pendingCount->fetchColumn() !== 1 || $trackedMatchRow === false
        || $trackedMatchRow['message_type'] !== 'create' || $trackedMatchRow['opponent'] !== 'TSV Changed') {
        throw new RuntimeException('Editing an unsent match must replace its pending creation with the latest state.');
    }

    $requestData = array_replace($bookingData, [
        'team_id' => (string) $teamId,
        'opponent' => 'FC Request',
    ]);
    $request = $bookingService->create($requestData, $trainer);
    $approval = $bookingService->editPendingRequest(
        $request['occurrence_id'],
        array_replace($requestData, ['official_referee' => '0']),
        $manager,
        true
    );
    if ($approval['approved'] !== 1) {
        throw new RuntimeException('The match request must be approved before its SpielPlus email is queued.');
    }
    $pendingCount->execute(['email' => $recipient]);
    if ((int) $pendingCount->fetchColumn() !== 2) {
        throw new RuntimeException('Approving a match request must queue its SpielPlus email.');
    }

    $notSentMatch = $bookingService->create(array_replace($bookingData, [
        'starts_at' => '2031-06-08T09:00',
        'ends_at' => '2031-06-08T11:00',
        'opponent' => 'FC Never',
    ]), $manager);
    $notSentAssignment = $pdo->prepare(
        'SELECT id FROM booking_resource_assignments WHERE occurrence_id = :occurrence_id ORDER BY id LIMIT 1'
    );
    $notSentAssignment->execute(['occurrence_id' => $notSentMatch['occurrence_id']]);
    $bookingService->cancel((int) $notSentAssignment->fetchColumn(), $manager, 'one', true);
    $pendingCount->execute(['email' => $recipient]);
    $notSentPending = $pdo->prepare(
        "SELECT COUNT(*) FROM spielplus_notifications
         WHERE recipient_email = :email AND occurrence_id = :occurrence_id AND status = 'pending'"
    );
    $notSentPending->execute(['email' => $recipient, 'occurrence_id' => $notSentMatch['occurrence_id']]);
    if ((int) $pendingCount->fetchColumn() !== 2 || (int) $notSentPending->fetchColumn() !== 0) {
        throw new RuntimeException('Deleting an unsent creation must remove it instead of sending create and cancel.');
    }

    $preview = $service->manualDeliveryPreview();
    $bookingNotifications = new BookingNotificationService($pdo, new FakeSpielplusMailer(), $config);
    $manualCount = $service->pendingMailCount() + $bookingNotifications->pendingMailCount();
    $dashboard = Views::dashboard(['role' => 'manager'], [], 'csrf');
    $mailPage = Views::bookingMails(
        $bookingNotifications->queuedMailOverview(),
        $bookingNotifications->deliveryHistory(),
        1,
        $manualCount,
        'csrf',
        $service->queuedMailOverview(),
        $service->deliveryHistory()
    );
    if (count($preview) !== 1 || $manualCount !== 1
        || !str_contains($preview[0]['body'], 'TSV Changed')
        || !str_contains($preview[0]['body'], 'Platz/Plätze: ' . $pitchName)
        || !str_contains($preview[0]['body'], 'FC Request')
        || str_contains($dashboard, 'Mails versenden')
        || !str_contains($mailPage, 'Mails versenden (<span data-pending-mail-count>1</span>)')
        || !str_contains($mailPage, 'TSV Changed')) {
        throw new RuntimeException('The Mailversand page must list and count coalesced SpielPlus messages.');
    }
    $manualResult = $service->sendNow();
    $pendingCount->execute(['email' => $recipient]);
    if ($manualResult['sent_recipients'] !== 1 || $manualResult['sent_notifications'] !== 2
        || $manualResult['errors'] !== [] || (int) $pendingCount->fetchColumn() !== 0
        || count($mailer->messages) !== 2) {
        throw new RuntimeException('Manual send must send the latest queued SpielPlus states in one bundled email.');
    }

    $assignment = $pdo->prepare(
        'SELECT id FROM booking_resource_assignments WHERE occurrence_id = :occurrence_id ORDER BY id LIMIT 1'
    );
    $assignment->execute(['occurrence_id' => $created['occurrence_id']]);
    $cancelled = $bookingService->cancel((int) $assignment->fetchColumn(), $manager, 'one', true);
    if ($cancelled['cancelled'] !== 1) {
        throw new RuntimeException('The match must be deleted before its cancellation is queued.');
    }
    $pendingCount->execute(['email' => $recipient]);
    $cancellationCount = $pdo->prepare(
        "SELECT COUNT(*) FROM spielplus_notifications
         WHERE recipient_email = :email AND status = 'pending' AND message_type = 'cancel'"
    );
    $cancellationCount->execute(['email' => $recipient]);
    if ((int) $pendingCount->fetchColumn() !== 1 || (int) $cancellationCount->fetchColumn() !== 1
        || count($mailer->messages) !== 2) {
        throw new RuntimeException('A previously sent SpielPlus creation must become a queued cancellation.');
    }

    $preview = $service->manualDeliveryPreview();
    if (count($preview) !== 1 || !str_contains($preview[0]['body'], 'Meldung: Spiel absagen')
        || !str_contains($preview[0]['body'], 'Platz/Plätze: ' . $pitchName)) {
        throw new RuntimeException('The manual preview must show the queued cancellation state.');
    }
    $manualResult = $service->sendNow();
    $pendingCount->execute(['email' => $recipient]);
    if ($manualResult['sent_recipients'] !== 1 || $manualResult['sent_notifications'] !== 1
        || $manualResult['errors'] !== [] || (int) $pendingCount->fetchColumn() !== 0
        || count($mailer->messages) !== 3
        || !str_contains($mailer->messages[2]['text'], 'Meldung: Spiel absagen')) {
        throw new RuntimeException('Manual send must send the final cancellation state in one email.');
    }

    $settings->save('booking', array_replace($updatedSettings, [
        'spielplus_contact_name' => '',
        'spielplus_contact_email' => '',
    ]));
    if ($service->enqueue($match, false)) {
        throw new RuntimeException('SpielPlus emails must not be queued without a configured contact.');
    }
} finally {
    $pdo->prepare('DELETE FROM spielplus_notifications WHERE recipient_email = ?')->execute([$recipient]);
    $settings->save('booking', $originalSettings);
}
