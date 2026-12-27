<?php
declare(strict_types=1);

namespace App;

use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use PDO;
use RuntimeException;
use Throwable;

final class PushService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config,
        private readonly ?WebPush $client = null
    ) {
    }

    public function publicKey(): string
    {
        foreach (['WEB_PUSH_PUBLIC_KEY', 'WEB_PUSH_PRIVATE_KEY', 'WEB_PUSH_SUBJECT'] as $key) {
            if (!$this->config->has($key) || trim($this->config->get($key)) === '') {
                throw new RuntimeException('Push-Benachrichtigungen sind noch nicht eingerichtet.');
            }
        }
        return $this->config->get('WEB_PUSH_PUBLIC_KEY');
    }

    public function subscribe(int $userId, array $data, string $userAgent = ''): void
    {
        $this->publicKey();
        $endpoint = $data['endpoint'] ?? null;
        $publicKey = $data['keys']['p256dh'] ?? null;
        $auth = $data['keys']['auth'] ?? null;
        $encoding = $data['contentEncoding'] ?? null;
        if (!is_string($endpoint) || strlen($endpoint) > 2048 || !$this->validEndpoint($endpoint)
            || !is_string($publicKey) || !$this->validKey($publicKey, 65)
            || !is_string($auth) || !$this->validKey($auth, 16)
            || !in_array($encoding, ['aes128gcm', 'aesgcm'], true)) {
            throw new RuntimeException('Die Push-Anmeldung ist ungültig oder wird nicht unterstützt.');
        }
        $hash = hash('sha256', $endpoint, true);
        $deviceLabel = self::deviceLabel($userAgent);
        $this->pdo->beginTransaction();
        try {
            $eligible = $this->pdo->prepare(
                "SELECT u.id FROM users u JOIN beta_users b ON b.user_id = u.id
                 WHERE u.id = :id AND u.status = 'active' FOR UPDATE"
            );
            $eligible->execute(['id' => $userId]);
            if ($eligible->fetchColumn() === false) {
                throw new RuntimeException('Push-Benachrichtigungen sind nur für aktive Beta-Benutzer verfügbar.');
            }
            $find = $this->pdo->prepare('SELECT id, user_id FROM push_subscriptions WHERE endpoint_hash = :hash FOR UPDATE');
            $find->execute(['hash' => $hash]);
            $existing = $find->fetch(PDO::FETCH_ASSOC);
            if ($existing !== false && (int) $existing['user_id'] === $userId) {
                $this->pdo->prepare(
                    'UPDATE push_subscriptions SET public_key = ?, auth_token = ?, content_encoding = ?,
                     device_label = ?, registered_at = COALESCE(registered_at, UTC_TIMESTAMP()) WHERE id = ?'
                )->execute([$publicKey, $auth, $encoding, $deviceLabel, $existing['id']]);
            } else {
                $delete = $this->pdo->prepare('DELETE FROM push_subscriptions WHERE endpoint_hash = :hash');
                $delete->execute(['hash' => $hash]);
                $insert = $this->pdo->prepare(
                    'INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, public_key, auth_token, content_encoding, device_label, registered_at)
                     VALUES (:user_id, :endpoint, :endpoint_hash, :public_key, :auth_token, :content_encoding, :device_label, UTC_TIMESTAMP())'
                );
                $insert->execute([
                    'user_id' => $userId, 'endpoint' => $endpoint, 'endpoint_hash' => $hash,
                    'public_key' => $publicKey, 'auth_token' => $auth, 'content_encoding' => $encoding,
                    'device_label' => $deviceLabel,
                ]);
            }
            $this->pdo->prepare(
                'INSERT INTO push_preferences (user_id, enabled) VALUES (:id, 1)
                 ON DUPLICATE KEY UPDATE enabled = 1'
            )->execute(['id' => $userId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function subscriptionId(int $userId, string $endpoint): ?int
    {
        if ($endpoint === '' || strlen($endpoint) > 2048) {
            throw new RuntimeException('Die Push-Gerätekennung ist ungültig.');
        }
        $statement = $this->pdo->prepare(
            'SELECT id FROM push_subscriptions WHERE user_id = :user_id AND endpoint_hash = :hash'
        );
        $statement->execute(['user_id' => $userId, 'hash' => hash('sha256', $endpoint, true)]);
        $id = $statement->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function devices(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, device_label, registered_at FROM push_subscriptions WHERE user_id = ? ORDER BY id DESC'
        );
        $statement->execute([$userId]);
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'label' => $row['device_label'] ?? 'Unbekanntes Gerät / Browser',
            'registered_at' => $row['registered_at'] === null ? null : str_replace(' ', 'T', $row['registered_at']) . 'Z',
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function removeDevice(int $userId, int $id): void
    {
        $statement = $this->pdo->prepare('DELETE FROM push_subscriptions WHERE user_id = ? AND id = ?');
        $statement->execute([$userId, $id]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Das Gerät wurde nicht gefunden.');
        }
    }

    private static function deviceLabel(string $userAgent): string
    {
        $browser = match (true) {
            str_contains($userAgent, 'Edg/') || str_contains($userAgent, 'EdgA/') || str_contains($userAgent, 'EdgiOS/') => 'Edge',
            str_contains($userAgent, 'SamsungBrowser/') => 'Samsung Internet',
            str_contains($userAgent, 'OPR/') || str_contains($userAgent, 'Opera') => 'Opera',
            str_contains($userAgent, 'Firefox/') || str_contains($userAgent, 'FxiOS/') => 'Firefox',
            str_contains($userAgent, 'Chrome/') || str_contains($userAgent, 'CriOS/') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => 'Unbekannter Browser',
        };
        $device = match (true) {
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'iPad') => 'iPad',
            str_contains($userAgent, 'iPhone') || str_contains($userAgent, 'iPod') => 'iPhone',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Macintosh') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => 'Unbekanntes Gerät',
        };
        return $browser . ' · ' . $device;
    }

    public function unsubscribe(int $userId, string $endpoint): void
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM push_subscriptions WHERE user_id = :user_id AND endpoint_hash = :hash'
        );
        $statement->execute(['user_id' => $userId, 'hash' => hash('sha256', $endpoint, true)]);
    }

    public function enqueue(
        int $userId,
        string $heading,
        string $expiresAt,
        ?int $occurrenceId,
        bool $requiresAction,
        string $summary = ''
    ): void {
        if ($summary !== '') {
            $heading .= "\n" . $summary;
        }
        if (mb_strlen($heading) > 255) {
            $heading = mb_substr($heading, 0, 254) . '…';
        }
        $statement = $this->pdo->prepare(
            "INSERT INTO push_deliveries
                (subscription_id, heading, target_occurrence_id, requires_action, expires_at, next_attempt_at)
             SELECT s.id, :heading, :occurrence_id, :requires_action, :expires_at, UTC_TIMESTAMP()
             FROM push_subscriptions s
             JOIN users u ON u.id = s.user_id AND u.status = 'active'
             JOIN beta_users b ON b.user_id = u.id
             LEFT JOIN push_preferences p ON p.user_id = u.id
             WHERE s.user_id = :user_id AND COALESCE(p.enabled, 1) = 1"
        );
        $statement->execute([
            'heading' => $heading, 'occurrence_id' => $occurrenceId,
            'requires_action' => (int) $requiresAction, 'expires_at' => $expiresAt, 'user_id' => $userId,
        ]);
    }

    /** @param null|callable(int, string): void $onSent */
    public function process(?callable $onSent = null): array
    {
        $this->pdo->exec('DELETE FROM push_deliveries WHERE expires_at <= UTC_TIMESTAMP()');
        $rows = $this->pdo->query(
            "SELECT d.id
             FROM push_deliveries d
             JOIN push_subscriptions s ON s.id = d.subscription_id
             JOIN users u ON u.id = s.user_id AND u.status = 'active'
             JOIN beta_users b ON b.user_id = u.id
             LEFT JOIN push_preferences p ON p.user_id = u.id
             WHERE d.next_attempt_at <= UTC_TIMESTAMP() AND COALESCE(p.enabled, 1) = 1
             ORDER BY d.id LIMIT 100"
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $webPush = $this->client ?? new WebPush(['VAPID' => [
            'subject' => $this->config->get('WEB_PUSH_SUBJECT'),
            'publicKey' => $this->publicKey(),
            'privateKey' => $this->config->get('WEB_PUSH_PRIVATE_KEY'),
        ]], ['TTL' => 3600], 10, ['allow_redirects' => false]);
        $errors = [];
        $pending = $this->pdo->prepare(
            "SELECT d.*, s.endpoint, s.public_key, s.auth_token, s.content_encoding,
                    u.id AS recipient_id, u.username AS recipient_username
             FROM push_deliveries d
             JOIN push_subscriptions s ON s.id = d.subscription_id
             JOIN users u ON u.id = s.user_id AND u.status = 'active'
             JOIN beta_users b ON b.user_id = u.id
             LEFT JOIN push_preferences p ON p.user_id = u.id
             WHERE d.id = :id AND d.next_attempt_at <= UTC_TIMESTAMP()
               AND d.expires_at > UTC_TIMESTAMP() AND COALESCE(p.enabled, 1) = 1
             FOR UPDATE"
        );
        foreach ($rows as $queued) {
            $sentRecipient = null;
            try {
                $this->pdo->beginTransaction();
                $pending->execute(['id' => $queued['id']]);
                $row = $pending->fetch(PDO::FETCH_ASSOC);
                if ($row === false) {
                    $this->pdo->commit();
                    continue;
                }
                if (!$this->validEndpoint($row['endpoint'])) {
                    throw new RuntimeException('Nicht unterstützter Push-Dienst.');
                }
                $subscription = new Subscription(
                    $row['endpoint'], $row['public_key'], $row['auth_token'], $row['content_encoding']
                );
                [$heading, $summary] = explode("\n", $row['heading'], 2) + [1 => ''];
                // Like e-mail links, this signs in the recipient even if someone else is logged in on the device.
                $token = (new AuthService($this->pdo))->createBookingAccessToken(
                    (int) $row['recipient_id'],
                    $row['target_occurrence_id'] === null ? null : (int) $row['target_occurrence_id']
                );
                $payload = json_encode([
                    'title' => $summary === '' ? 'VfL Kaufering' : $heading,
                    'body' => $summary === '' ? $heading : $summary,
                    'url' => '/?page=booking-access&token=' . $token,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $report = $webPush->sendOneNotification($subscription, $payload);
                $status = $report->getResponse()?->getStatusCode();
                if ($report->isSubscriptionExpired()) {
                    $this->pdo->prepare('DELETE FROM push_subscriptions WHERE id = ?')->execute([$row['subscription_id']]);
                } elseif ($report->isSuccess() && $status !== null && $status >= 200 && $status < 300) {
                    $this->pdo->prepare('DELETE FROM push_deliveries WHERE id = ?')->execute([$row['id']]);
                    $sentRecipient = [(int) $row['recipient_id'], $row['recipient_username']];
                } else {
                    throw new RuntimeException('Push-Dienst meldet Fehler: ' . ($status ?? 'Verbindung'));
                }
                $this->pdo->commit();
            } catch (Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                $this->pdo->prepare(
                    'UPDATE push_deliveries SET attempts = attempts + 1,
                     next_attempt_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE) WHERE id = ?'
                )->execute([$queued['id']]);
                $errors[] = 'Push-Zustellung ' . $queued['id'] . ' fehlgeschlagen: ' . $exception->getMessage();
                continue;
            }
            if ($sentRecipient !== null && $onSent !== null) {
                $onSent(...$sentRecipient);
            }
        }
        return $errors;
    }

    private function validEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        return in_array($host, ['fcm.googleapis.com', 'updates.push.services.mozilla.com'], true)
            || $host === 'web.push.apple.com' || str_ends_with($host, '.web.push.apple.com')
            || $host === 'notify.windows.com' || str_ends_with($host, '.notify.windows.com');
    }

    private function validKey(string $key, int $length): bool
    {
        if (!preg_match('/\A[A-Za-z0-9_-]+\z/', $key)) {
            return false;
        }
        $decoded = base64_decode(strtr($key, '-_', '+/'), true);
        return $decoded !== false && strlen($decoded) === $length;
    }
}
