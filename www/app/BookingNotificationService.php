<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

final class BookingNotificationService
{
    private const TIME_ZONE = 'Europe/Berlin';
    private const MATCH_REQUEST_PREFIX = "match-request-v1\n";
    private const NOTICE_PREFIX = "booking-notice-v1\n";
    private const CHANGE_REQUEST_HEADINGS = [
        'Neue Änderungsanfrage', 'Änderungsanfrage geändert',
        'Neue Stornierungsanfrage', 'Stornierungsanfrage geändert',
    ];
    private const REQUEST_DASHBOARD_HEADINGS = [
        'Neue Buchungsanfrage', 'Buchungsanfrage geändert',
        'Neue Änderungsanfrage', 'Änderungsanfrage geändert',
        'Neue Stornierungsanfrage', 'Stornierungsanfrage geändert',
    ];
    private ?array $deliverySettings = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly MailSender $mailer,
        private readonly Config $config
    ) {
    }

    public static function matchRequestBody(string $title, array $fields): string
    {
        return self::MATCH_REQUEST_PREFIX . json_encode(
            ['title' => $title, 'fields' => $fields],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );
    }

    public static function noticeBody(string $intro, array $fields): string
    {
        return self::NOTICE_PREFIX . json_encode(
            ['intro' => $intro, 'fields' => array_values($fields)],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );
    }

    public function notify(
        array $recipient,
        string $subject,
        string $heading,
        string $icon,
        string $body,
        string $impactAt,
        ?int $targetOccurrenceId = null,
        bool $requiresAction = false,
        ?array $deliverySchedule = null,
        bool $queuePush = true,
        bool $queueMail = true
    ): array {
        if (!in_array($icon, ['pitch', 'vehicle', 'cabin'], true)) {
            throw new \RuntimeException('Das E-Mail-Symbol ist ungültig.');
        }

        $now = new DateTimeImmutable('now', new DateTimeZone(self::TIME_ZONE));
        $impact = new DateTimeImmutable($impactAt, new DateTimeZone(self::TIME_ZONE));
        if ($impact <= $now) {
            return [];
        }
        if ($queuePush) {
            (new PushService($this->pdo, $this->config))->enqueue(
                (int) $recipient['id'], $heading, $impact->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                $targetOccurrenceId, $requiresAction, $this->pushSummary($body)
            );
        }
        $email = trim((string) ($recipient['email'] ?? ''));
        if ($email === '' || !$queueMail) {
            return [];
        }
        $digestAt = $this->nextDigestAt($now);
        $coalesceChange = !$requiresAction && $heading === 'Buchung geändert' && $targetOccurrenceId !== null;
        $ownsTransaction = $coalesceChange && !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            if ($coalesceChange) {
                $lockOccurrence = $this->pdo->prepare(
                    'SELECT id FROM booking_occurrences WHERE id = :id FOR UPDATE'
                );
                $lockOccurrence->execute(['id' => $targetOccurrenceId]);
                $pending = $this->pdo->prepare(
                    "SELECT id FROM booking_notifications
                     WHERE recipient_id = :recipient_id AND target_occurrence_id = :occurrence_id
                       AND heading = 'Buchung geändert' AND requires_action = 0 AND status = 'pending'
                     ORDER BY id FOR UPDATE"
                );
                $pending->execute([
                    'recipient_id' => (int) $recipient['id'],
                    'occurrence_id' => $targetOccurrenceId,
                ]);
                $pendingIds = array_map('intval', $pending->fetchAll(PDO::FETCH_COLUMN));
                if ($pendingIds !== []) {
                    $firstId = array_shift($pendingIds);
                    $update = $this->pdo->prepare(
                        "UPDATE booking_notifications
                         SET recipient_email = :recipient_email, recipient_name = :recipient_name,
                             subject = :subject, icon = :icon, body = :body, impact_at = :impact_at
                         WHERE id = :id AND status = 'pending'"
                    );
                    $update->execute([
                        'recipient_email' => $email,
                        'recipient_name' => (string) ($recipient['name'] ?? ''),
                        'subject' => $subject,
                        'icon' => $icon,
                        'body' => $body,
                        'impact_at' => $impact->format('Y-m-d H:i:s'),
                        'id' => $firstId,
                    ]);
                    if ($pendingIds !== []) {
                        $marks = implode(',', array_fill(0, count($pendingIds), '?'));
                        $this->pdo->prepare(
                            "DELETE FROM booking_notifications WHERE status = 'pending' AND id IN ({$marks})"
                        )->execute($pendingIds);
                    }
                    if ($ownsTransaction) {
                        $this->pdo->commit();
                    }
                    return [];
                }
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO booking_notifications
                    (recipient_id, recipient_email, recipient_name, subject, heading, icon, body, impact_at,
                     digest_at, target_occurrence_id, requires_action, next_attempt_at, force_delivery)
                 SELECT id, :recipient_email, :recipient_name, :subject, :heading, :icon, :body, :impact_at,
                        :digest_at, :target_occurrence_id, :requires_action, :next_attempt_at, :force_delivery
                 FROM users WHERE id = :recipient_id AND booking_notifications_enabled = 1'
            );
            $insert->execute([
                'recipient_id' => (int) $recipient['id'],
                'recipient_email' => $email,
                'recipient_name' => (string) ($recipient['name'] ?? ''),
                'subject' => $subject,
                'heading' => $heading,
                'icon' => $icon,
                'body' => $body,
                'impact_at' => $impact->format('Y-m-d H:i:s'),
                'digest_at' => $deliverySchedule['digest_at'] ?? $digestAt->format('Y-m-d H:i:s'),
                'target_occurrence_id' => $targetOccurrenceId,
                'requires_action' => $requiresAction ? 1 : 0,
                'next_attempt_at' => $deliverySchedule['next_attempt_at'] ?? $now->format('Y-m-d H:i:s'),
                'force_delivery' => $deliverySchedule['force_delivery'] ?? 0,
            ]);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return [];
    }

    public function cancelPendingActionNotifications(int $occurrenceId, ?string $requestType = null): void
    {
        if ($occurrenceId <= 0) {
            return;
        }
        $typeFilter = match ($requestType) {
            'booking' => " AND heading IN ('Neue Buchungsanfrage', 'Buchungsanfrage geändert')",
            'change' => " AND heading IN ('Neue Änderungsanfrage', 'Änderungsanfrage geändert',
                                         'Neue Stornierungsanfrage', 'Stornierungsanfrage geändert')",
            null => '',
            default => throw new \RuntimeException('Der Anfragetyp ist ungültig.'),
        };
        $statement = $this->pdo->prepare(
            "UPDATE booking_notifications
             SET status = 'cancelled'
             WHERE target_occurrence_id = :occurrence_id
               AND requires_action = 1 AND status IN ('pending', 'sending'){$typeFilter}"
        );
        $statement->execute(['occurrence_id' => $occurrenceId]);
        // Push deliveries keep the details in further lines below the heading.
        $pushTypeFilter = str_replace('AND heading', "AND SUBSTRING_INDEX(heading, '\\n', 1)", $typeFilter);
        $statement = $this->pdo->prepare(
            "DELETE FROM push_deliveries WHERE target_occurrence_id = :occurrence_id
             AND requires_action = 1{$pushTypeFilter}"
        );
        $statement->execute(['occurrence_id' => $occurrenceId]);
    }

    public function processScheduled(): array
    {
        $this->recoverStaleClaims();
        $this->cancelExpiredNotifications();
        $this->purgeExpiredDeliveries();
        $urgent = $this->dispatch('urgent');
        $forced = $this->dispatch('digest', true);
        $digest = $this->dispatch('digest');

        return $this->mergeResults($this->mergeResults($urgent, $forced), $digest);
    }

    public function sendNow(): array
    {
        $this->recoverStaleClaims();
        $this->cancelExpiredNotifications();
        $statement = $this->pdo->prepare(
            "UPDATE booking_notifications SET force_delivery = 1, next_attempt_at = :now
             WHERE status = 'pending'"
        );
        $statement->execute(['now' => $this->now()->format('Y-m-d H:i:s')]);
        return $this->mergeResults($this->dispatch('urgent'), $this->dispatch('digest', true));
    }

    public function pendingMailCount(): int
    {
        $groups = $this->manualDeliveryGroups($this->now(), false);
        return count($groups['urgent']) + count($groups['digest']);
    }

    public function manualDeliveryPreview(): array
    {
        $now = $this->now();
        $groups = $this->manualDeliveryGroups($now, true);
        $preview = [];
        foreach ($groups as $mode => $recipients) {
            foreach ($recipients as $rows) {
                [, $text, $subject] = $this->render($rows, $mode, true);
                $preview[] = [
                    'recipient_name' => (string) $rows[0]['recipient_name'],
                    'recipient_email' => (string) $rows[0]['recipient_email'],
                    'subject' => $subject,
                    'scheduled_at' => min(array_map(
                        fn(array $row): DateTimeImmutable => $this->automaticDeliveryAt($row, $now),
                        $rows
                    ))->format('d.m.Y, H:i'),
                    'body' => $text,
                ];
            }
        }
        return $preview;
    }

    public function queuedMailOverview(): array
    {
        $now = $this->now();
        $query = $this->pdo->prepare(
            "SELECT n.*, d.status AS digest_run_status, d.sent_at AS digest_run_sent_at,
                    d.next_attempt_at AS digest_run_next_attempt_at
             FROM booking_notifications n
             LEFT JOIN booking_notification_digest_runs d
               ON d.recipient_id = n.recipient_id AND d.digest_date = :run_date
             WHERE n.status IN ('pending', 'sending') AND n.impact_at > :now
             ORDER BY n.recipient_id, n.id"
        );
        $query->execute(['run_date' => $now->format('Y-m-d'), 'now' => $now->format('Y-m-d H:i:s')]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $groups = [];
        $threshold = $this->urgencyThreshold($now)->format('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $mode = $row['impact_at'] <= $threshold ? 'urgent' : 'digest';
            $key = $mode . ':' . $row['status'] . ':' . ($mode === 'digest' ? $row['force_delivery'] : '0')
                . ':' . $row['recipient_id'];
            $groups[$key]['mode'] = $mode;
            $groups[$key]['rows'][] = $row;
        }
        $preview = [];
        foreach ($groups as $group) {
            $items = $group['rows'];
            [, $text, $subject] = $this->render($items, $group['mode'], true);
            $sending = $items[0]['status'] === 'sending';
            $failed = count(array_filter($items, static fn(array $row): bool => $row['last_error'] !== null)) > 0;
            $preview[] = [
                'recipient_name' => $items[0]['recipient_name'],
                'recipient_email' => $items[0]['recipient_email'],
                'subject' => $subject,
                'scheduled_at' => $sending ? '' : min(array_map(
                    fn(array $row): DateTimeImmutable => $this->automaticDeliveryAt($row, $now),
                    $items
                ))->format('d.m.Y, H:i'),
                'body' => $text,
                'status' => $sending ? 'Wird versendet' : ($failed ? 'Erneuter Versand vorgemerkt' : 'Vorgemerkt'),
            ];
        }
        return $preview;
    }

    public function deliveryHistory(int $page = 1, int $pageSize = 25): array
    {
        $pageSize = max(1, $pageSize);
        $cutoff = $this->deliveryCutoff();
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM booking_notification_deliveries WHERE sent_at >= ?');
        $count->execute([$cutoff]);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $pageSize));
        $page = max(1, min($page, $pages));
        $query = $this->pdo->prepare(
            'SELECT recipient_name, recipient_email, subject, body, sent_at
             FROM booking_notification_deliveries WHERE sent_at >= :cutoff
             ORDER BY sent_at DESC, id DESC LIMIT :limit OFFSET :offset'
        );
        $query->bindValue(':cutoff', $cutoff);
        $query->bindValue(':limit', $pageSize, PDO::PARAM_INT);
        $query->bindValue(':offset', ($page - 1) * $pageSize, PDO::PARAM_INT);
        $query->execute();
        return [
            'items' => $query->fetchAll(PDO::FETCH_ASSOC),
            'page' => $page,
            'page_count' => $pages,
            'total' => $total,
        ];
    }

    private function deliveryCutoff(): string
    {
        return $this->now()->modify('-' . $this->deliverySettings()['retention_days'] . ' days')->format('Y-m-d H:i:s');
    }

    private function purgeExpiredDeliveries(): void
    {
        $cutoff = $this->deliveryCutoff();
        $this->pdo->prepare('DELETE FROM booking_notification_deliveries WHERE sent_at < ?')->execute([$cutoff]);
        $this->pdo->prepare("DELETE FROM booking_notifications WHERE status = 'sent' AND sent_at < ?")->execute([$cutoff]);
    }

    private function manualDeliveryGroups(DateTimeImmutable $now, bool $includeContents): array
    {
        $columns = $includeContents
            ? 'n.*, d.status AS digest_run_status, d.sent_at AS digest_run_sent_at, d.next_attempt_at AS digest_run_next_attempt_at'
            : 'n.recipient_id, n.impact_at';
        $statement = $this->pdo->prepare(
            "SELECT {$columns}
             FROM booking_notifications n
             JOIN users u ON u.id = n.recipient_id AND u.booking_notifications_enabled = 1
             LEFT JOIN booking_notification_digest_runs d
               ON d.recipient_id = n.recipient_id AND d.digest_date = :run_date
             WHERE (n.status = 'pending' OR (n.status = 'sending' AND n.claimed_at <= :stale))
               AND n.impact_at > :current_time
               AND (n.impact_at <= :threshold OR NOT EXISTS (
                   SELECT 1 FROM booking_notification_digest_runs d
                   WHERE d.recipient_id = n.recipient_id AND d.digest_date = :digest_date
                     AND d.status = 'sending' AND d.claimed_at > :stale_run
               ))
             ORDER BY n.recipient_id, n.id"
        );
        $stale = $now->modify('-15 minutes')->format('Y-m-d H:i:s');
        $threshold = $this->urgencyThreshold($now)->format('Y-m-d H:i:s');
        $statement->execute([
            'stale' => $stale,
            'stale_run' => $stale,
            'threshold' => $threshold,
            'digest_date' => $now->format('Y-m-d'),
            'run_date' => $now->format('Y-m-d'),
            'current_time' => $now->format('Y-m-d H:i:s'),
        ]);
        $groups = ['urgent' => [], 'digest' => []];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $mode = $row['impact_at'] <= $threshold ? 'urgent' : 'digest';
            if ($includeContents) {
                $groups[$mode][(int) $row['recipient_id']][] = $row;
            } else {
                $groups[$mode][(int) $row['recipient_id']] = true;
            }
        }
        return $groups;
    }

    private function automaticDeliveryAt(array $row, DateTimeImmutable $now): DateTimeImmutable
    {
        $zone = new DateTimeZone(self::TIME_ZONE);
        $ready = $row['status'] === 'sending' ? $now
            : max($now, new DateTimeImmutable((string) $row['next_attempt_at'], $zone));
        if ((int) $row['force_delivery'] === 1) {
            return $ready;
        }
        $impact = new DateTimeImmutable((string) $row['impact_at'], $zone);
        $urgent = max($ready, $impact->setTimestamp($impact->getTimestamp() - $this->deliverySettings()['urgency_hours'] * 3600));
        $digest = max($ready, new DateTimeImmutable((string) $row['digest_at'], $zone));
        if ($row['digest_run_sent_at'] !== null) {
            $digest = max($digest, $this->nextDigestAt(new DateTimeImmutable((string) $row['digest_run_sent_at'], $zone)));
        } elseif ($row['digest_run_status'] === 'pending') {
            $digest = max($digest, new DateTimeImmutable((string) $row['digest_run_next_attempt_at'], $zone));
        }
        return min($urgent, $digest);
    }

    private function dispatch(string $mode, bool $force = false, ?array $recipientIds = null): array
    {
        $now = $this->now();
        $threshold = $this->urgencyThreshold($now)->format('Y-m-d H:i:s');
        $recipientFilter = '';
        $parameters = ['threshold' => $threshold, 'now' => $now->format('Y-m-d H:i:s')];
        if ($mode === 'urgent') {
            $condition = 'impact_at <= :threshold';
        } else {
            $condition = 'impact_at > :threshold';
            if ($force) {
                $condition .= ' AND force_delivery = 1';
            } else {
                $condition .= ' AND digest_at <= :digest_now';
                $parameters['digest_now'] = $now->format('Y-m-d H:i:s');
            }
        }
        if ($recipientIds !== null) {
            $recipientIds = array_values(array_unique(array_filter(array_map('intval', $recipientIds))));
            if ($recipientIds === []) {
                return ['sent_recipients' => 0, 'sent_notifications' => 0, 'errors' => []];
            }
            $placeholders = [];
            foreach ($recipientIds as $index => $recipientId) {
                $key = 'recipient_' . $index;
                $placeholders[] = ':' . $key;
                $parameters[$key] = $recipientId;
            }
            $recipientFilter = ' AND recipient_id IN (' . implode(', ', $placeholders) . ')';
        }

        $dailyLimit = '';
        if ($mode === 'digest' && !$force) {
            $dailyLimit = " AND NOT EXISTS (
                SELECT 1 FROM booking_notification_digest_runs d
                WHERE d.recipient_id = booking_notifications.recipient_id
                  AND d.digest_date = :digest_date
                  AND d.sent_at >= :digest_slot
            )";
            $parameters['digest_date'] = $now->format('Y-m-d');
            $parameters['digest_slot'] = $this->latestDigestAt($now)->format('Y-m-d H:i:s');
        }
        $statement = $this->pdo->prepare(
            "SELECT DISTINCT recipient_id FROM booking_notifications
             WHERE status = 'pending' AND next_attempt_at <= :now
               AND {$condition}{$recipientFilter}{$dailyLimit}
             ORDER BY recipient_id"
        );
        $statement->execute($parameters);
        $recipientIds = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
        $result = ['sent_recipients' => 0, 'sent_notifications' => 0, 'errors' => []];
        foreach ($recipientIds as $recipientId) {
            if ($mode === 'digest' && !$this->claimDigestSlot($recipientId, $now, $force)) {
                continue;
            }
            $rows = $this->claimRecipientNotifications($recipientId, $mode, $force, $threshold, $now);
            if ($rows === []) {
                if ($mode === 'digest') {
                    $this->releaseDigestSlot($recipientId, $now);
                }
                continue;
            }
            if ($mode === 'digest') {
                foreach ($rows as &$row) {
                    $row['digest_date'] = $now->format('Y-m-d');
                }
                unset($row);
            }
            try {
                $this->pdo->prepare(
                    "UPDATE booking_notifications SET status = 'cancelled', claimed_at = NULL
                     WHERE recipient_id = :recipient_id AND status = 'sending' AND impact_at <= :now"
                )->execute(['recipient_id' => $recipientId, 'now' => $this->now()->format('Y-m-d H:i:s')]);
                $activeRows = $this->pdo->prepare(
                    "SELECT id FROM booking_notifications WHERE recipient_id = :recipient_id AND status = 'sending'"
                );
                $activeRows->execute(['recipient_id' => $recipientId]);
                $activeIds = array_map('intval', $activeRows->fetchAll(PDO::FETCH_COLUMN));
                $rows = array_values(array_filter($rows, static fn(array $row): bool => in_array((int) $row['id'], $activeIds, true)));
                if ($rows === []) {
                    if ($mode === 'digest') {
                        $this->releaseDigestSlot($recipientId, $now);
                    }
                    continue;
                }
                [, $archiveText] = $this->render($rows, $mode, true);
                $archiveText = str_replace('[Link wird beim Versand erstellt]', '[Persönlicher Link entfernt]', $archiveText);
                [$html, $text, $subject] = $this->render($rows, $mode);
                $this->mailer->send((string) $rows[0]['recipient_email'], $subject, $html, $text);
                $sentAt = $this->now();
                $this->markSent($rows, $sentAt, $mode);
                $result['sent_recipients']++;
                $result['sent_notifications'] += count($rows);
                try {
                    $archive = $this->pdo->prepare(
                        'INSERT INTO booking_notification_deliveries
                         (recipient_id, recipient_name, recipient_email, subject, body, sent_at)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    );
                    $archive->execute([
                        $recipientId, $rows[0]['recipient_name'], $rows[0]['recipient_email'],
                        $subject, $archiveText, $sentAt->format('Y-m-d H:i:s'),
                    ]);
                } catch (Throwable $exception) {
                    error_log('Booking notification archive failed: ' . $exception->getMessage());
                    $result['errors'][] = 'Eine versendete Benachrichtigung konnte nicht archiviert werden.';
                }
            } catch (Throwable $exception) {
                $this->markFailed($rows, $exception, $now, $mode);
                error_log('Booking notification delivery failed: ' . $exception->getMessage());
                $result['errors'][] = $rows[0]['recipient_email'] . ': Die Benachrichtigung konnte nicht versendet werden.';
            }
        }

        return $result;
    }

    private function claimRecipientNotifications(
        int $recipientId,
        string $mode,
        bool $force,
        string $threshold,
        DateTimeImmutable $now
    ): array {
        $condition = $mode === 'urgent' ? 'impact_at <= :threshold' : 'impact_at > :threshold';
        if ($mode === 'digest') {
            $condition .= $force ? ' AND force_delivery = 1' : ' AND digest_at <= :digest_now';
        }

        $this->pdo->beginTransaction();
        try {
            $recipient = $this->pdo->prepare('SELECT booking_notifications_enabled FROM users WHERE id = :id FOR UPDATE');
            $recipient->execute(['id' => $recipientId]);
            if (!(bool) $recipient->fetchColumn()) {
                $this->pdo->commit();
                return [];
            }
            $statement = $this->pdo->prepare(
                "SELECT * FROM booking_notifications
                 WHERE recipient_id = :recipient_id AND status = 'pending'
                   AND next_attempt_at <= :now AND impact_at > :event_now AND {$condition}
                 ORDER BY id FOR UPDATE"
            );
            $parameters = [
                'recipient_id' => $recipientId,
                'now' => $now->format('Y-m-d H:i:s'),
                'event_now' => $now->format('Y-m-d H:i:s'),
                'threshold' => $threshold,
            ];
            if ($mode === 'digest' && !$force) {
                $parameters['digest_now'] = $now->format('Y-m-d H:i:s');
            }
            $statement->execute($parameters);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            if ($rows !== []) {
                $ids = array_map('intval', array_column($rows, 'id'));
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $claim = $this->pdo->prepare(
                    "UPDATE booking_notifications
                     SET status = 'sending', claimed_at = ?, attempts = attempts + 1
                     WHERE id IN ({$placeholders})"
                );
                $claim->execute(array_merge([$now->format('Y-m-d H:i:s')], $ids));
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

    private function markSent(array $rows, DateTimeImmutable $now, string $mode): void
    {
        $ids = array_map('intval', array_column($rows, 'id'));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                "UPDATE booking_notifications
                 SET status = 'sent', sent_at = ?, claimed_at = NULL, last_error = NULL
                 WHERE id IN ({$placeholders}) AND status = 'sending'"
            );
            $statement->execute(array_merge([$now->format('Y-m-d H:i:s')], $ids));
            if ($mode === 'digest') {
                $this->updateDigestSlot($rows[0], $now, 'sent', null);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function markFailed(array $rows, Throwable $exception, DateTimeImmutable $now, string $mode): void
    {
        $ids = array_map('intval', array_column($rows, 'id'));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                "UPDATE booking_notifications
                 SET status = 'pending', next_attempt_at = ?, claimed_at = NULL, last_error = ?
                 WHERE id IN ({$placeholders}) AND status = 'sending'"
            );
            $nextAttempt = $now->modify('+15 minutes');
            $message = mb_substr($exception->getMessage(), 0, 1000);
            $statement->execute(array_merge([
                $nextAttempt->format('Y-m-d H:i:s'),
                $message,
            ], $ids));
            if ($mode === 'digest') {
                $this->updateDigestSlot($rows[0], $nextAttempt, 'pending', $message);
            }
            $this->pdo->commit();
        } catch (Throwable $failure) {
            $this->pdo->rollBack();
            throw $failure;
        }
    }

    private function claimDigestSlot(int $recipientId, DateTimeImmutable $now, bool $force): bool
    {
        $digestDate = $now->format('Y-m-d');
        $nowText = $now->format('Y-m-d H:i:s');
        $this->pdo->beginTransaction();
        try {
            $insert = $this->pdo->prepare(
                "INSERT IGNORE INTO booking_notification_digest_runs
                    (recipient_id, digest_date, status, claimed_at, next_attempt_at)
                 VALUES (:recipient_id, :digest_date, 'sending', :claimed_at, :next_attempt_at)"
            );
            $insert->execute([
                'recipient_id' => $recipientId,
                'digest_date' => $digestDate,
                'claimed_at' => $nowText,
                'next_attempt_at' => $nowText,
            ]);
            if ($insert->rowCount() > 0) {
                $this->pdo->commit();
                return true;
            }

            $lookup = $this->pdo->prepare(
                'SELECT status, claimed_at, next_attempt_at, sent_at FROM booking_notification_digest_runs
                 WHERE recipient_id = :recipient_id AND digest_date = :digest_date FOR UPDATE'
            );
            $lookup->execute(['recipient_id' => $recipientId, 'digest_date' => $digestDate]);
            $run = $lookup->fetch(PDO::FETCH_ASSOC);
            if ($run === false
                || (!$force && $run['sent_at'] !== null
                    && $run['sent_at'] >= $this->latestDigestAt($now)->format('Y-m-d H:i:s'))
                || ($run['status'] === 'sending' && $run['claimed_at'] !== null
                    && $run['claimed_at'] > $now->modify('-15 minutes')->format('Y-m-d H:i:s'))
                || (!$force && $run['next_attempt_at'] > $nowText)) {
                $this->pdo->commit();
                return false;
            }

            $update = $this->pdo->prepare(
                "UPDATE booking_notification_digest_runs
                 SET status = 'sending', claimed_at = :claimed_at, next_attempt_at = :next_attempt_at
                 WHERE recipient_id = :recipient_id AND digest_date = :digest_date"
            );
            $update->execute([
                'claimed_at' => $nowText,
                'next_attempt_at' => $nowText,
                'recipient_id' => $recipientId,
                'digest_date' => $digestDate,
            ]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function releaseDigestSlot(int $recipientId, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare(
            "UPDATE booking_notification_digest_runs
             SET status = 'pending', claimed_at = NULL, next_attempt_at = :now
             WHERE recipient_id = :recipient_id AND digest_date = :digest_date AND status = 'sending'"
        );
        $statement->execute([
            'now' => $now->format('Y-m-d H:i:s'),
            'recipient_id' => $recipientId,
            'digest_date' => $now->format('Y-m-d'),
        ]);
    }

    private function updateDigestSlot(array $row, DateTimeImmutable $when, string $status, ?string $error): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE booking_notification_digest_runs
             SET status = :status, claimed_at = NULL, next_attempt_at = :next_attempt_at,
                 last_error = :last_error, sent_at = COALESCE(:sent_at, sent_at)
             WHERE recipient_id = :recipient_id AND digest_date = :digest_date'
        );
        $statement->execute([
            'status' => $status,
            'next_attempt_at' => $when->format('Y-m-d H:i:s'),
            'last_error' => $error,
            'sent_at' => $status === 'sent' ? $when->format('Y-m-d H:i:s') : null,
            'recipient_id' => (int) $row['recipient_id'],
            'digest_date' => (string) ($row['digest_date'] ?? $when->format('Y-m-d')),
        ]);
    }

    private function recoverStaleClaims(): void
    {
        $now = $this->now();
        $statement = $this->pdo->prepare(
            "UPDATE booking_notifications
             SET status = 'pending', claimed_at = NULL, next_attempt_at = :now
             WHERE status = 'sending' AND claimed_at <= :stale"
        );
        $statement->execute([
            'now' => $now->format('Y-m-d H:i:s'),
            'stale' => $now->modify('-15 minutes')->format('Y-m-d H:i:s'),
        ]);
        $statement = $this->pdo->prepare(
            "UPDATE booking_notification_digest_runs
             SET status = 'pending', claimed_at = NULL, next_attempt_at = :now
             WHERE status = 'sending' AND claimed_at <= :stale"
        );
        $statement->execute([
            'now' => $now->format('Y-m-d H:i:s'),
            'stale' => $now->modify('-15 minutes')->format('Y-m-d H:i:s'),
        ]);
    }

    private function cancelExpiredNotifications(): void
    {
        $statement = $this->pdo->prepare(
            "UPDATE booking_notifications n
             LEFT JOIN booking_occurrences o ON o.id = n.target_occurrence_id
             SET n.status = 'cancelled', n.claimed_at = NULL
             WHERE n.status = 'pending' AND (n.impact_at <= :now OR (
                 o.id IS NOT NULL AND o.starts_at <= UTC_TIMESTAMP()
                 AND n.heading NOT IN ('Neue Änderungsanfrage', 'Änderungsanfrage geändert')
             ))"
        );
        $statement->execute(['now' => $this->now()->format('Y-m-d H:i:s')]);
    }

    private function render(array $rows, string $mode, bool $preview = false): array
    {
        $single = count($rows) === 1;
        $heading = $single
            ? (string) $rows[0]['heading']
            : ($mode === 'urgent' ? 'Zeitkritische Buchungsmitteilungen' : 'Buchungsübersicht');
        $subject = $this->deliverySubject($rows, $mode);
        $icon = (string) $rows[0]['icon'];
        $html = Mailer::header($heading, $icon)
            . '<tr><td style="padding:28px 32px"><p style="font-size:16px;margin:0 0 20px">Hallo '
            . Security::escape((string) $rows[0]['recipient_name']) . ',</p>';
        $text = 'Hallo ' . $rows[0]['recipient_name'] . ",\n\n";
        if ($mode === 'digest') {
            $intro = 'hier ist eine Übersicht über neue und geänderte Termine:';
            $html .= '<p style="font-size:16px;margin:0 0 20px">' . Security::escape($intro) . '</p>';
            $text .= $intro . "\n\n";
        }
        $auth = $preview ? null : new AuthService($this->pdo);
        foreach ($rows as $row) {
            $isRequestDashboard = in_array($row['heading'], self::REQUEST_DASHBOARD_HEADINGS, true);
            $linkTarget = in_array($row['heading'], self::CHANGE_REQUEST_HEADINGS, true)
                ? null : $row['target_occurrence_id'];
            $hasLinkTarget = $isRequestDashboard || $linkTarget !== null;
            $url = !$hasLinkTarget ? null : ($preview ? '[Link wird beim Versand erstellt]'
                : $this->bookingUrl($auth, (int) $row['recipient_id'], $linkTarget));
            $body = (string) $row['body'];
            $cardHeading = $single ? '' : (string) $row['heading'];
            $textHeading = $cardHeading;
            if (str_starts_with($body, self::MATCH_REQUEST_PREFIX)) {
                $match = $this->matchRequestDetails($body);
                $notice = [
                    'intro' => 'eine neue Buchungsanfrage wartet auf Bearbeitung.',
                    'fields' => array_merge([['Kategorie', $match['title']]], $match['fields']),
                ];
            } elseif (str_starts_with($body, self::NOTICE_PREFIX)) {
                $notice = $this->noticeDetails($body);
            } else {
                $notice = ['intro' => $this->formatLegacyLabels($this->formatLegacyRecurrenceLines($body)), 'fields' => []];
                $textHeading = (string) $row['heading'];
            }
            if ($mode === 'digest' && $row['heading'] === 'Neuer Termin angelegt') {
                $creationIntro = 'Ein Termin wurde für deine Mannschaft angelegt.';
                if ($notice['intro'] === $creationIntro) {
                    $notice['intro'] = '';
                } elseif (str_starts_with($notice['intro'], $creationIntro . "\n\n")) {
                    $notice['intro'] = substr($notice['intro'], strlen($creationIntro) + 2);
                }
            }
            foreach ($notice['fields'] as &$field) {
                if (preg_match('/^(Datum(?: \/ Uhrzeit)?) \(erster (?:betroffener )?Termin\)$/', $field[0], $match)) {
                    $field[0] = $match[1];
                    $field[1] .= "\n(erster Termin)";
                }
                if ($field[0] === 'Wiederholung') {
                    $field[1] = $this->formatLegacyRecurrence($field[1]);
                } elseif ($field[0] === 'Änderungen') {
                    $field[1] = $this->formatLegacyLabels($this->formatLegacyRecurrenceLines($field[1]));
                }
            }
            unset($field);
            $html .= Mailer::card($notice['intro'], $notice['fields'], $url, 'Buchung öffnen', true, $cardHeading);
            $text .= ($textHeading === '' ? '' : $textHeading . "\n")
                . ($notice['intro'] === '' ? '' : $notice['intro'] . "\n\n");
            foreach ($notice['fields'] as [$label, $value]) {
                $text .= $label . ': ' . $value . "\n";
            }
            $text .= $url === null ? "\n" : "Buchung öffnen:\n{$url}\n\n";
        }
        $html .= '</td></tr>' . Mailer::footer();

        return [$html, rtrim($text), $subject];
    }

    private function deliverySubject(array $rows, string $mode): string
    {
        return count($rows) === 1 && $mode === 'urgent'
            ? (string) $rows[0]['subject']
            : ($mode === 'urgent' ? 'Dringende Buchungsmitteilungen' : 'Buchungsübersicht');
    }

    private function formatLegacyRecurrence(string $value): string
    {
        return preg_replace_callback(
            '/, bis (\d{4}-\d{2}-\d{2})(?=$|[ \t]*→)/u',
            static fn(array $match): string => "\nbis "
                . Recurrence::parseLocalDateTime($match[1] . 'T00:00')->format('d.m.Y'),
            $value
        ) ?? throw new \RuntimeException('Das Wiederholungsdatum konnte nicht formatiert werden.');
    }

    private function formatLegacyLabels(string $text): string
    {
        return preg_replace_callback(
            '/^(Datum(?: \/ Uhrzeit)?) \(erster (?:betroffener )?Termin\):([^\r\n]*)/m',
            static fn(array $match): string => $match[1] . ':' . $match[2] . "\n(erster Termin)",
            $text
        ) ?? throw new \RuntimeException('Die Datumsangaben konnten nicht formatiert werden.');
    }

    private function formatLegacyRecurrenceLines(string $text): string
    {
        return preg_replace_callback(
            '/^Wiederholung: (?=(?:täglich|wöchentlich|monatlich|jährlich|Regeltermin|Einzeltermin))([^\r\n]*)/mu',
            fn(array $match): string => 'Wiederholung: ' . $this->formatLegacyRecurrence($match[1]),
            $text
        ) ?? throw new \RuntimeException('Die Wiederholungsangaben konnten nicht formatiert werden.');
    }

    private function matchRequestDetails(string $body): array
    {
        $details = json_decode(substr($body, strlen(self::MATCH_REQUEST_PREFIX)), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($details) || !isset($details['title'], $details['fields'])
            || !is_string($details['title']) || !is_array($details['fields'])) {
            throw new \RuntimeException('Die Spielanfrage-Benachrichtigung ist ungültig.');
        }
        foreach ($details['fields'] as $field) {
            if (!is_array($field) || count($field) !== 2
                || !isset($field[0], $field[1]) || !is_string($field[0]) || !is_string($field[1])) {
                throw new \RuntimeException('Die Spielanfrage-Benachrichtigung enthält ungültige Angaben.');
            }
        }
        return $details;
    }

    private function noticeDetails(string $body): array
    {
        $details = json_decode(substr($body, strlen(self::NOTICE_PREFIX)), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($details) || !isset($details['intro'], $details['fields'])
            || !is_string($details['intro']) || !is_array($details['fields'])) {
            throw new \RuntimeException('Die Buchungsbenachrichtigung ist ungültig.');
        }
        foreach ($details['fields'] as $field) {
            if (!is_array($field) || count($field) !== 2
                || !isset($field[0], $field[1]) || !is_string($field[0]) || !is_string($field[1])) {
                throw new \RuntimeException('Die Buchungsbenachrichtigung enthält ungültige Angaben.');
            }
        }
        return $details;
    }

    /** Visible on lock screens: internal notes, reasons and requester names stay out. */
    private function pushSummary(string $body): string
    {
        if (!str_starts_with($body, self::NOTICE_PREFIX)) {
            return '';
        }
        $fields = array_column($this->noticeDetails($body)['fields'], 1, 0);
        $changes = $fields['Änderungen'] ?? $fields['Angefragte Änderung'] ?? '';
        $lines = [
            implode(' · ', array_filter([$fields['Kategorie'] ?? '', $fields['Gegner'] ?? ''])),
            str_replace("\n", ' ', $fields['Datum / Uhrzeit'] ?? ''),
            $changes === '' ? ($fields['Ressource'] ?? '') : preg_replace('/\s*\n\s*/', ' · ', $changes),
        ];
        return implode("\n", array_filter($lines));
    }

    private function bookingUrl(AuthService $auth, int $recipientId, mixed $targetOccurrenceId): ?string
    {
        $occurrenceId = $targetOccurrenceId === null ? null : (int) $targetOccurrenceId;
        if ($occurrenceId !== null) {
            $statement = $this->pdo->prepare('SELECT 1 FROM booking_occurrences WHERE id = :id');
            $statement->execute(['id' => $occurrenceId]);
            if ($statement->fetchColumn() === false) {
                return null;
            }
        }
        $token = $auth->createBookingAccessToken($recipientId, $occurrenceId);
        return rtrim($this->config->get('APP_URL'), '/')
            . '/?page=booking-access&token=' . rawurlencode($token);
    }

    private function nextDigestAt(DateTimeImmutable $now): DateTimeImmutable
    {
        $next = null;
        foreach ([$now, $now->modify('+1 day')] as $day) {
            foreach (explode(', ', $this->deliverySettings()['digest_time']) as $time) {
                [$hour, $minute] = array_map('intval', explode(':', $time));
                $candidate = $day->setTime($hour, $minute);
                if ($candidate > $now && ($next === null || $candidate < $next)) {
                    $next = $candidate;
                }
            }
        }
        return $next ?? throw new \RuntimeException('Der nächste Sammelzeitpunkt konnte nicht ermittelt werden.');
    }

    private function latestDigestAt(DateTimeImmutable $now): DateTimeImmutable
    {
        $latest = null;
        foreach ([$now->modify('-1 day'), $now] as $day) {
            foreach (explode(', ', $this->deliverySettings()['digest_time']) as $time) {
                [$hour, $minute] = array_map('intval', explode(':', $time));
                $candidate = $day->setTime($hour, $minute);
                if ($candidate <= $now && ($latest === null || $candidate > $latest)) {
                    $latest = $candidate;
                }
            }
        }
        return $latest ?? throw new \RuntimeException('Der letzte Sammelzeitpunkt konnte nicht ermittelt werden.');
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(self::TIME_ZONE));
    }

    private function urgencyThreshold(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->setTimestamp($now->getTimestamp() + $this->deliverySettings()['urgency_hours'] * 3600);
    }

    private function deliverySettings(): array
    {
        return $this->deliverySettings ??= (new FunctionalSettings($this->pdo))->get('notifications');
    }

    private function mergeResults(array $first, array $second): array
    {
        return [
            'sent_recipients' => $first['sent_recipients'] + $second['sent_recipients'],
            'sent_notifications' => $first['sent_notifications'] + $second['sent_notifications'],
            'errors' => array_merge($first['errors'], $second['errors']),
        ];
    }
}
