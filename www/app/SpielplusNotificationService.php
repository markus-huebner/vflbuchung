<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

final class SpielplusNotificationService
{
    private const TIME_ZONE = 'Europe/Berlin';

    public function __construct(
        private readonly PDO $pdo,
        private readonly MailSender $mailer
    ) {
    }

    public function enqueue(array $match, bool $officialReferee): bool
    {
        return $this->enqueueMessage($match, $officialReferee, 'create', null);
    }

    public function enqueueCreation(array $match, bool $officialReferee, int $occurrenceId): bool
    {
        return $this->enqueueMessage($match, $officialReferee, 'create', $occurrenceId);
    }

    public function enqueueUpdate(array $match, bool $officialReferee, int $occurrenceId): bool
    {
        return $this->enqueueMessage($match, $officialReferee, 'update', $occurrenceId);
    }

    public function enqueueCancellation(array $match, int $occurrenceId): bool
    {
        return $this->enqueueMessage($match, false, 'cancel', $occurrenceId);
    }

    public function refreshPending(array $match, int $occurrenceId): bool
    {
        $details = $this->gameNotificationDetails($match, false, $occurrenceId);
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $query = $this->pdo->prepare(
                "SELECT id FROM spielplus_notifications
                 WHERE occurrence_id = :occurrence_id AND status = 'pending'
                 ORDER BY id FOR UPDATE"
            );
            $query->execute(['occurrence_id' => $occurrenceId]);
            $ids = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
            if ($ids === []) {
                if ($ownsTransaction) {
                    $this->pdo->commit();
                }
                return false;
            }
            $this->updatePendingDetails($ids, $details, null, null, null);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return true;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function discardPending(int $occurrenceId): void
    {
        $this->pdo->prepare(
            "DELETE FROM spielplus_notifications
             WHERE occurrence_id = :occurrence_id AND status = 'pending'"
        )->execute(['occurrence_id' => $occurrenceId]);
    }

    private function enqueueMessage(
        array $match,
        bool $officialReferee,
        string $messageType,
        ?int $occurrenceId
    ): bool {
        $settings = (new FunctionalSettings($this->pdo))->get('booking');
        $email = trim((string) $settings['spielplus_contact_email']);
        if ($email === '' || ($match['event_type'] ?? '') !== 'match'
            || trim((string) ($match['opponent'] ?? '')) === '') {
            return false;
        }
        if ($occurrenceId !== null && $occurrenceId < 1) {
            throw new \RuntimeException('Die Spielzuordnung für die SpielPlus-Mail ist ungültig.');
        }
        $details = $this->gameNotificationDetails($match, $officialReferee, $occurrenceId);
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $pendingRows = [];
            if ($occurrenceId !== null) {
                $query = $this->pdo->prepare(
                    "SELECT id, message_type FROM spielplus_notifications
                     WHERE occurrence_id = :occurrence_id AND status = 'pending'
                     ORDER BY id FOR UPDATE"
                );
                $query->execute(['occurrence_id' => $occurrenceId]);
                $pendingRows = $query->fetchAll(PDO::FETCH_ASSOC);
            }
            if ($pendingRows !== [] && $messageType === 'cancel'
                && $pendingRows[0]['message_type'] === 'create') {
                $this->deletePendingRows(array_map('intval', array_column($pendingRows, 'id')));
                if ($ownsTransaction) {
                    $this->pdo->commit();
                }
                return true;
            }
            if ($pendingRows !== []) {
                $effectiveType = $messageType === 'update' && $pendingRows[0]['message_type'] === 'create'
                    ? 'create'
                    : $messageType;
                $ids = array_map('intval', array_column($pendingRows, 'id'));
                $this->updatePendingDetails(
                    $ids,
                    $details,
                    $email,
                    (string) $settings['spielplus_contact_name'],
                    $effectiveType
                );
                if ($ownsTransaction) {
                    $this->pdo->commit();
                }
                return true;
            }

            $now = new DateTimeImmutable('now', new DateTimeZone(self::TIME_ZONE));
            $insert = $this->pdo->prepare(
                "INSERT INTO spielplus_notifications
                    (recipient_email, recipient_name, team_name, resource_names, opponent, message_type, occurrence_id,
                     game_date, game_start_time, official_referee, digest_at, next_attempt_at)
                 VALUES
                    (:recipient_email, :recipient_name, :team_name, :resource_names, :opponent, :message_type, :occurrence_id,
                     :game_date, :game_start_time, :official_referee, :digest_at, :next_attempt_at)"
            );
            $insert->execute([
                'recipient_email' => $email,
                'recipient_name' => (string) $settings['spielplus_contact_name'],
                'team_name' => $details['team_name'],
                'resource_names' => $details['resource_names'],
                'opponent' => $details['opponent'],
                'message_type' => $messageType,
                'occurrence_id' => $occurrenceId,
                'game_date' => $details['game_date'],
                'game_start_time' => $details['game_start_time'],
                'official_referee' => $details['official_referee'],
                'digest_at' => $this->nextDigestAt($now)->format('Y-m-d H:i:s'),
                'next_attempt_at' => $now->format('Y-m-d H:i:s'),
            ]);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return true;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function gameNotificationDetails(
        array $match,
        bool $officialReferee,
        ?int $occurrenceId = null
    ): array
    {
        $opponent = trim((string) ($match['opponent'] ?? ''));
        if (($match['event_type'] ?? '') !== 'match' || $opponent === '') {
            throw new \RuntimeException('Für die SpielPlus-Mail fehlen Spiel oder Gegner.');
        }
        $kickoff = substr((string) ($match['game_start_time'] ?? ''), 0, 5);
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $kickoff) !== 1) {
            throw new \RuntimeException('Der Anstoß für die SpielPlus-Mail ist ungültig.');
        }
        $startsAtValue = $match['starts_at'] ?? null;
        if (!is_string($startsAtValue) || trim($startsAtValue) === '') {
            throw new \RuntimeException('Das Spieldatum für die SpielPlus-Mail fehlt.');
        }
        $startsAt = (new DateTimeImmutable($startsAtValue, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone(self::TIME_ZONE));
        [$hour, $minute] = array_map('intval', explode(':', $kickoff));
        $kickoffAt = $startsAt->setTime($hour, $minute);
        if ($kickoffAt < $startsAt) {
            $kickoffAt = $kickoffAt->modify('+1 day');
        }
        $resourceNames = trim((string) ($match['resource_names'] ?? ''));
        if ($resourceNames === '' && $occurrenceId !== null) {
            $resourceQuery = $this->pdo->prepare(
                'SELECT GROUP_CONCAT(DISTINCT r.name ORDER BY r.name SEPARATOR \', \')
                 FROM booking_resource_assignments a
                 JOIN resources r ON r.id = a.resource_id
                 WHERE a.occurrence_id = :occurrence_id'
            );
            $resourceQuery->execute(['occurrence_id' => $occurrenceId]);
            $resourceNames = trim((string) $resourceQuery->fetchColumn());
        }
        return [
            'team_name' => trim((string) ($match['team_name'] ?? '')) ?: null,
            'resource_names' => $resourceNames ?: null,
            'opponent' => $opponent,
            'game_date' => $kickoffAt->format('Y-m-d'),
            'game_start_time' => $kickoff . ':00',
            'official_referee' => (int) $officialReferee,
        ];
    }

    private function updatePendingDetails(
        array $ids,
        array $details,
        ?string $email,
        ?string $name,
        ?string $messageType
    ): void {
        $id = array_shift($ids);
        $sets = 'team_name = :team_name, resource_names = :resource_names,
                 opponent = :opponent, game_date = :game_date,
                 game_start_time = :game_start_time';
        $parameters = [
            'team_name' => $details['team_name'],
            'resource_names' => $details['resource_names'],
            'opponent' => $details['opponent'],
            'game_date' => $details['game_date'],
            'game_start_time' => $details['game_start_time'],
            'id' => $id,
        ];
        if ($email !== null && $name !== null && $messageType !== null) {
            $sets .= ', recipient_email = :recipient_email, recipient_name = :recipient_name,
                      message_type = :message_type, official_referee = :official_referee';
            $parameters += [
                'recipient_email' => $email,
                'recipient_name' => $name,
                'message_type' => $messageType,
                'official_referee' => $details['official_referee'],
            ];
        }
        $this->pdo->prepare(
            "UPDATE spielplus_notifications SET {$sets} WHERE id = :id AND status = 'pending'"
        )->execute($parameters);
        if ($ids !== []) {
            $this->deletePendingRows($ids);
        }
    }

    private function deletePendingRows(array $ids): void
    {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $this->pdo->prepare(
            "DELETE FROM spielplus_notifications WHERE status = 'pending' AND id IN ({$marks})"
        )->execute($ids);
    }

    public function processScheduled(bool $includeNotDue = false): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone(self::TIME_ZONE));
        $nowText = $now->format('Y-m-d H:i:s');
        $this->pdo->prepare(
            "UPDATE spielplus_notifications SET status = 'pending', claimed_at = NULL
             WHERE status = 'sending' AND claimed_at < :stale"
        )->execute(['stale' => $now->modify('-10 minutes')->format('Y-m-d H:i:s')]);

        $digestFilter = $includeNotDue ? '' : ' AND digest_at <= :digest_cutoff';
        $recipients = $this->pdo->prepare(
            "SELECT DISTINCT recipient_email FROM spielplus_notifications
             WHERE status = 'pending'{$digestFilter} AND next_attempt_at <= :attempt_cutoff
             ORDER BY recipient_email"
        );
        $recipientParameters = ['attempt_cutoff' => $nowText];
        if (!$includeNotDue) {
            $recipientParameters['digest_cutoff'] = $nowText;
        }
        $recipients->execute($recipientParameters);
        $result = ['sent_recipients' => 0, 'sent_notifications' => 0, 'errors' => []];
        foreach ($recipients->fetchAll(PDO::FETCH_COLUMN) as $email) {
            $lockName = 'spielplus_' . substr(hash('sha256', (string) $email), 0, 48);
            $lock = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 0)');
            $lock->execute(['lock_name' => $lockName]);
            if ((int) $lock->fetchColumn() !== 1) {
                continue;
            }
            try {
                $rows = $this->claimRecipient((string) $email, $nowText, $includeNotDue);
                if ($rows === []) {
                    continue;
                }
                try {
                    [$html, $text, $subject] = $this->render($rows);
                    $this->mailer->send((string) $email, $subject, $html, $text);
                    $this->markSent($rows, $nowText);
                    $result['sent_recipients']++;
                    $result['sent_notifications'] += count($rows);
                } catch (Throwable $exception) {
                    $this->releaseForRetry($rows, $now);
                    $result['errors'][] = 'SpielPlus-Sammelmail konnte nicht versendet werden: '
                        . $exception->getMessage();
                }
            } finally {
                $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                $release->execute(['lock_name' => $lockName]);
            }
        }
        return $result;
    }

    public function sendNow(): array
    {
        $nowText = (new DateTimeImmutable('now', new DateTimeZone(self::TIME_ZONE)))->format('Y-m-d H:i:s');
        $this->pdo->prepare(
            "UPDATE spielplus_notifications SET next_attempt_at = :now
             WHERE status = 'pending'"
        )->execute(['now' => $nowText]);
        return $this->processScheduled(true);
    }

    public function pendingMailCount(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(DISTINCT recipient_email)
             FROM spielplus_notifications WHERE status = 'pending'"
        )->fetchColumn();
    }

    public function queuedMailOverview(): array
    {
        $rows = $this->pdo->query(
            "SELECT * FROM spielplus_notifications
             WHERE status IN ('pending', 'sending')
             ORDER BY recipient_email, status, id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['recipient_email'] . ':' . $row['status']][] = $row;
        }
        $overview = [];
        foreach ($groups as $recipientRows) {
            [, $body, $subject] = $this->render($recipientRows);
            $sending = $recipientRows[0]['status'] === 'sending';
            $failed = count(array_filter(
                $recipientRows,
                static fn(array $row): bool => $row['last_error'] !== null
            )) > 0;
            $scheduledAt = null;
            foreach ($recipientRows as $row) {
                $digestAt = new DateTimeImmutable((string) $row['digest_at'], new DateTimeZone(self::TIME_ZONE));
                $attemptAt = new DateTimeImmutable((string) $row['next_attempt_at'], new DateTimeZone(self::TIME_ZONE));
                $availableAt = $digestAt > $attemptAt ? $digestAt : $attemptAt;
                if ($scheduledAt === null || $availableAt < $scheduledAt) {
                    $scheduledAt = $availableAt;
                }
            }
            $overview[] = [
                'recipient_name' => (string) $recipientRows[0]['recipient_name'],
                'recipient_email' => (string) $recipientRows[0]['recipient_email'],
                'subject' => $subject,
                'scheduled_at' => $sending ? '' : ($scheduledAt?->format('d.m.Y, H:i') ?? ''),
                'body' => $body,
                'status' => $sending ? 'Wird versendet' : ($failed ? 'Erneuter Versand vorgemerkt' : 'Vorgemerkt'),
            ];
        }
        return $overview;
    }

    public function deliveryHistory(int $page = 1, int $pageSize = 25): array
    {
        $pageSize = max(1, $pageSize);
        $count = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM (
                SELECT recipient_email, sent_at FROM spielplus_notifications
                WHERE status = 'sent' GROUP BY recipient_email, sent_at
             ) AS deliveries"
        )->fetchColumn();
        $pageCount = max(1, (int) ceil($count / $pageSize));
        $page = max(1, min($page, $pageCount));
        $deliveries = $this->pdo->prepare(
            "SELECT recipient_email, sent_at FROM spielplus_notifications
             WHERE status = 'sent' GROUP BY recipient_email, sent_at
             ORDER BY sent_at DESC, recipient_email LIMIT :limit OFFSET :offset"
        );
        $deliveries->bindValue(':limit', $pageSize, PDO::PARAM_INT);
        $deliveries->bindValue(':offset', ($page - 1) * $pageSize, PDO::PARAM_INT);
        $deliveries->execute();
        $items = [];
        $rowsQuery = $this->pdo->prepare(
            "SELECT * FROM spielplus_notifications
             WHERE status = 'sent' AND recipient_email = :email AND sent_at = :sent_at
             ORDER BY id"
        );
        foreach ($deliveries->fetchAll(PDO::FETCH_ASSOC) as $delivery) {
            $rowsQuery->execute([
                'email' => $delivery['recipient_email'],
                'sent_at' => $delivery['sent_at'],
            ]);
            $rows = $rowsQuery->fetchAll(PDO::FETCH_ASSOC);
            [, $body, $subject] = $this->render($rows);
            $items[] = [
                'recipient_name' => (string) $rows[0]['recipient_name'],
                'recipient_email' => (string) $delivery['recipient_email'],
                'subject' => $subject,
                'body' => $body,
                'sent_at' => (string) $delivery['sent_at'],
                'source' => 'SpielPlus',
            ];
        }
        return ['items' => $items, 'page' => $page, 'page_count' => $pageCount, 'total' => $count];
    }

    public function manualDeliveryPreview(): array
    {
        $rows = $this->pdo->query(
            "SELECT * FROM spielplus_notifications
             WHERE status = 'pending'
             ORDER BY recipient_email, id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $byRecipient = [];
        foreach ($rows as $row) {
            $byRecipient[(string) $row['recipient_email']][] = $row;
        }
        $preview = [];
        foreach ($byRecipient as $recipientRows) {
            [, $text, $subject] = $this->render($recipientRows);
            $scheduledAt = null;
            foreach ($recipientRows as $row) {
                $digestAt = new DateTimeImmutable((string) $row['digest_at'], new DateTimeZone(self::TIME_ZONE));
                $attemptAt = new DateTimeImmutable((string) $row['next_attempt_at'], new DateTimeZone(self::TIME_ZONE));
                $availableAt = $digestAt > $attemptAt ? $digestAt : $attemptAt;
                if ($scheduledAt === null || $availableAt < $scheduledAt) {
                    $scheduledAt = $availableAt;
                }
            }
            $preview[] = [
                'recipient_name' => (string) $recipientRows[0]['recipient_name'],
                'recipient_email' => (string) $recipientRows[0]['recipient_email'],
                'subject' => $subject,
                'scheduled_at' => $scheduledAt?->format('d.m.Y, H:i') ?? '',
                'body' => $text,
            ];
        }
        return $preview;
    }

    private function claimRecipient(string $email, string $now, bool $includeNotDue): array
    {
        $this->pdo->beginTransaction();
        try {
            $digestFilter = $includeNotDue ? '' : ' AND digest_at <= :digest_cutoff';
            $select = $this->pdo->prepare(
                "SELECT * FROM spielplus_notifications
                 WHERE recipient_email = :email AND status = 'pending'
                   {$digestFilter} AND next_attempt_at <= :attempt_cutoff
                 ORDER BY id FOR UPDATE"
            );
            $parameters = [
                'email' => $email,
                'attempt_cutoff' => $now,
            ];
            if (!$includeNotDue) {
                $parameters['digest_cutoff'] = $now;
            }
            $select->execute($parameters);
            $rows = $select->fetchAll(PDO::FETCH_ASSOC);
            if ($rows !== []) {
                $ids = array_map(static fn(array $row): int => (int) $row['id'], $rows);
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $update = $this->pdo->prepare(
                    "UPDATE spielplus_notifications SET status = 'sending', claimed_at = ?
                     WHERE id IN ({$marks}) AND status = 'pending'"
                );
                $update->execute(array_merge([$now], $ids));
            }
            $this->pdo->commit();
            return $rows;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function markSent(array $rows, string $sentAt): void
    {
        $ids = array_map(static fn(array $row): int => (int) $row['id'], $rows);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $this->pdo->prepare(
            "UPDATE spielplus_notifications
             SET status = 'sent', sent_at = ?, claimed_at = NULL, last_error = NULL
             WHERE status = 'sending' AND id IN ({$marks})"
        )->execute(array_merge([$sentAt], $ids));
    }

    private function releaseForRetry(array $rows, DateTimeImmutable $now): void
    {
        $ids = array_map(static fn(array $row): int => (int) $row['id'], $rows);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $this->pdo->prepare(
            "UPDATE spielplus_notifications
             SET status = 'pending', claimed_at = NULL, attempts = attempts + 1,
                 next_attempt_at = ?, last_error = 'Versand fehlgeschlagen'
             WHERE status = 'sending' AND id IN ({$marks})"
        )->execute(array_merge([$now->modify('+15 minutes')->format('Y-m-d H:i:s')], $ids));
    }

    private function render(array $rows): array
    {
        $subject = count($rows) === 1
            ? (($rows[0]['message_type'] ?? 'create') === 'cancel'
                ? 'SpielPlus: Spielabsage' : 'SpielPlus: Spiel zur Anlage')
            : 'SpielPlus: ' . count($rows) . ' Spielmeldungen';
        $name = trim((string) $rows[0]['recipient_name']);
        $html = Mailer::header('SpielPlus-Spiele', 'pitch')
            . '<tr><td style="padding:24px 32px">'
            . '<p>Hallo ' . Security::escape($name !== '' ? $name : 'SpielPlus-Team') . ',</p>'
            . '<p style="font-size:16px;margin:0 0 20px">'
            . 'Bitte folgende Spielmeldungen in SpielPlus berücksichtigen:</p>';
        $text = 'Hallo ' . ($name !== '' ? $name : 'SpielPlus-Team') . ",\n\n"
            . "Bitte folgende Spielmeldungen in SpielPlus berücksichtigen:\n";
        foreach ($rows as $row) {
            $fields = [
                ['Meldung', ($row['message_type'] ?? 'create') === 'cancel' ? 'Spiel absagen' : 'Spiel anlegen'],
                ['Mannschaft', (string) ($row['team_name'] ?? '') ?: 'Keine Mannschaft'],
                ['Platz/Plätze', (string) ($row['resource_names'] ?? '') ?: 'Nicht angegeben'],
                ['Gegner', (string) $row['opponent']],
                ['Datum', (new DateTimeImmutable((string) $row['game_date']))->format('d.m.Y')],
                ['Anstoß', substr((string) $row['game_start_time'], 0, 5) . ' Uhr'],
            ];
            if (($row['message_type'] ?? 'create') !== 'cancel') {
                $fields[] = ['Offiziellen Schiedsrichter ansetzen', (bool) $row['official_referee'] ? 'Ja' : 'Nein'];
            }
            $html .= Mailer::card('', $fields);
            $text .= "\n" . implode("\n", array_map(
                static fn(array $field): string => $field[0] . ': ' . $field[1],
                $fields
            )) . "\n";
        }
        return [$html . '</td></tr>' . Mailer::footer(), trim($text), $subject];
    }

    private function nextDigestAt(DateTimeImmutable $now): DateTimeImmutable
    {
        $settings = (new FunctionalSettings($this->pdo))->get('notifications');
        $next = null;
        foreach ([$now, $now->modify('+1 day')] as $day) {
            foreach (explode(', ', $settings['digest_time']) as $time) {
                [$hour, $minute] = array_map('intval', explode(':', $time));
                $candidate = $day->setTime($hour, $minute);
                if ($candidate > $now && ($next === null || $candidate < $next)) {
                    $next = $candidate;
                }
            }
        }
        return $next ?? throw new \RuntimeException('Der nächste Sammelzeitpunkt konnte nicht ermittelt werden.');
    }
}
