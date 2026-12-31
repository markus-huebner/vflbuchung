<?php
declare(strict_types=1);

namespace App;

use PDO;
use PDOException;
use RuntimeException;

final class DatabaseSetup
{
    private const EXAMPLE_BOOKINGS_PROCEDURE = 'seed_example_bookings_202610_202703';

    private const TABLES = [
        'users',
        'teams',
        'user_teams',
        'registration_requests',
        'registration_request_teams',
        'registration_access_tokens',
        'password_resets',
        'booking_access_tokens',
        'login_attempts',
        'user_login_events',
        'resource_categories',
        'resources',
        'booking_groups',
        'booking_types',
        'booking_occurrences',
        'booking_resource_assignments',
        'booking_cabin_assignments',
        'booking_change_requests',
        'booking_notifications',
        'booking_notification_digest_runs',
        'booking_overrides',
        'app_settings',
        'schema_migrations',
    ];

    private const DROP_ORDER = [
        'schema_migrations',
        'push_deliveries',
        'push_subscriptions',
        'push_preferences',
        'beta_users',
        'booking_overrides',
        'booking_notification_digest_runs',
        'booking_notification_deliveries',
        'spielplus_notifications',
        'booking_notifications',
        'spielplus_import_keys',
        'booking_change_requests',
        'booking_cabin_assignments',
        'booking_resource_assignments',
        'booking_types',
        'booking_occurrences',
        'booking_groups',
        'booking_access_tokens',
        'password_resets',
        'registration_access_tokens',
        'registration_request_teams',
        'registration_requests',
        'user_login_events',
        'user_teams',
        'teams',
        'resources',
        'resource_categories',
        'login_attempts',
        'app_settings',
        'users',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $databaseDirectory = __DIR__ . '/../database'
    ) {
    }

    public function status(): array
    {
        $statement = $this->pdo->query(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
        );
        $existing = array_fill_keys(
            array_map(static fn(array $row): string => (string) $row['TABLE_NAME'], $statement->fetchAll()),
            true
        );
        $requiredTables = array_values(array_diff(self::TABLES, ['schema_migrations', 'user_login_events']));
        $applicationTables = array_values(array_filter(
            $requiredTables,
            static fn(string $table): bool => $table !== 'schema_migrations' && isset($existing[$table])
        ));
        $tableCount = count($requiredTables);

        return [
            'existing_table_count' => count($applicationTables),
            'table_count' => $tableCount,
            'schema_complete' => count($applicationTables) === $tableCount,
        ];
    }

    public function hasTable(string $table): bool
    {
        if (!in_array($table, self::TABLES, true)) {
            return false;
        }

        $statement = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
        );
        $statement->execute(['table_name' => $table]);

        return $statement->fetchColumn() !== false;
    }

    public function migrate(): void
    {
        if (!$this->hasTable('booking_types') || !$this->hasTable('users')) {
            return;
        }

        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                migration VARCHAR(255) NOT NULL,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (migration)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci'
        );
        $lockName = 'vflbuchung_schema_' . substr(hash('sha256', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 40);
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 30)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Die Datenbankmigration konnte nicht gestartet werden.');
        }

        try {
            $applied = array_fill_keys(
                array_map('strval', $this->pdo->query('SELECT migration FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN)),
                true
            );
            foreach ($this->migrationFiles() as $name => $path) {
                if (isset($applied[$name])) {
                    continue;
                }
                $migration = require $path;
                if (!is_callable($migration)) {
                    throw new RuntimeException('Die Datenbankmigration ist ungültig: ' . $name);
                }
                $migration($this);
                $statement = $this->pdo->prepare('INSERT INTO schema_migrations (migration) VALUES (:migration)');
                $statement->execute(['migration' => $name]);
            }
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }

    public function migrationStatus(): array
    {
        $available = array_keys($this->migrationFiles());
        $applied = $this->hasTable('schema_migrations')
            ? array_map('strval', $this->pdo->query('SELECT migration FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN))
            : [];
        $pending = array_values(array_diff($available, $applied));

        return [
            'applied_count' => count($applied),
            'pending' => $pending,
            'pending_count' => count($pending),
        ];
    }

    private function migrationFiles(): array
    {
        $paths = glob($this->databaseDirectory . '/migrations/*.php');
        if ($paths === false) {
            throw new RuntimeException('Die Datenbankmigrationen konnten nicht gefunden werden.');
        }
        sort($paths, SORT_STRING);
        $migrations = [];
        foreach ($paths as $path) {
            $migrations[basename($path)] = $path;
        }

        return $migrations;
    }

    public function addNotificationForceDelivery(): void
    {
        if (!$this->hasColumn('booking_notifications', 'force_delivery')) {
            $this->pdo->exec(
                'ALTER TABLE booking_notifications ADD COLUMN force_delivery TINYINT(1) NOT NULL DEFAULT 0'
            );
        }
    }

    public function createNotificationDeliveries(): void
    {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS booking_notification_deliveries (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                recipient_id BIGINT UNSIGNED NOT NULL,
                recipient_name VARCHAR(241) NOT NULL,
                recipient_email VARCHAR(254) NOT NULL,
                subject VARCHAR(255) NOT NULL,
                body MEDIUMTEXT NOT NULL,
                sent_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_notification_deliveries_sent (sent_at, id),
                CONSTRAINT fk_notification_deliveries_recipient FOREIGN KEY (recipient_id)
                    REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
    }

    public function createSpielplusNotifications(): void
    {
        $this->pdo->exec('ALTER TABLE app_settings MODIFY setting_value TEXT NOT NULL');
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS spielplus_notifications (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                recipient_email VARCHAR(254) NOT NULL,
                recipient_name VARCHAR(241) NOT NULL,
                team_name VARCHAR(120) NULL,
                opponent VARCHAR(120) NOT NULL,
                game_date DATE NOT NULL,
                game_start_time TIME NOT NULL,
                official_referee TINYINT(1) NOT NULL DEFAULT 0,
                digest_at DATETIME NOT NULL,
                status ENUM('pending', 'sending', 'sent') NOT NULL DEFAULT 'pending',
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                next_attempt_at DATETIME NOT NULL,
                claimed_at DATETIME NULL,
                sent_at DATETIME NULL,
                last_error TEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_spielplus_notifications_due (status, digest_at, next_attempt_at),
                KEY idx_spielplus_notifications_recipient (recipient_email, status, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
    }

    public function addSpielplusCancellationType(): void
    {
        if (!$this->hasColumn('spielplus_notifications', 'message_type')) {
            $this->pdo->exec(
                "ALTER TABLE spielplus_notifications
                 ADD COLUMN message_type ENUM('create', 'cancel') NOT NULL DEFAULT 'create' AFTER opponent"
            );
        }
    }

    public function addSpielplusOccurrenceTracking(): void
    {
        if (!$this->hasColumn('spielplus_notifications', 'occurrence_id')) {
            $this->pdo->exec(
                "ALTER TABLE spielplus_notifications
                 MODIFY message_type ENUM('create', 'update', 'cancel') NOT NULL DEFAULT 'create',
                 ADD COLUMN occurrence_id BIGINT UNSIGNED NULL AFTER message_type,
                 ADD KEY idx_spielplus_notifications_occurrence (occurrence_id, status)"
            );
        }
        $this->linkUnambiguousPendingSpielplusNotifications();
    }

    public function addSpielplusResourceNames(): void
    {
        if (!$this->hasColumn('spielplus_notifications', 'resource_names')) {
            $this->pdo->exec(
                'ALTER TABLE spielplus_notifications ADD COLUMN resource_names TEXT NULL AFTER team_name'
            );
        }
        $this->pdo->exec(
            "UPDATE spielplus_notifications n
             JOIN (
                 SELECT a.occurrence_id, GROUP_CONCAT(DISTINCT r.name ORDER BY r.name SEPARATOR ', ') AS names
                 FROM booking_resource_assignments a
                 JOIN resources r ON r.id = a.resource_id
                 GROUP BY a.occurrence_id
             ) assigned_resources ON assigned_resources.occurrence_id = n.occurrence_id
             SET n.resource_names = assigned_resources.names
             WHERE n.occurrence_id IS NOT NULL AND n.resource_names IS NULL"
        );
    }

    private function linkUnambiguousPendingSpielplusNotifications(): void
    {
        $timezone = new \DateTimeZone('Europe/Berlin');
        $occurrences = $this->pdo->query(
            "SELECT id, team_name, opponent, game_start_time, starts_at
             FROM booking_occurrences
             WHERE event_type = 'match' AND opponent IS NOT NULL AND opponent <> ''"
        )->fetchAll();
        $occurrenceIds = [];
        foreach ($occurrences as $occurrence) {
            $kickoff = substr((string) $occurrence['game_start_time'], 0, 5);
            if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $kickoff) !== 1) {
                continue;
            }
            $startsAt = Recurrence::fromDatabase((string) $occurrence['starts_at'])->setTimezone($timezone);
            [$hour, $minute] = array_map('intval', explode(':', $kickoff));
            $kickoffAt = $startsAt->setTime($hour, $minute);
            if ($kickoffAt < $startsAt) {
                $kickoffAt = $kickoffAt->modify('+1 day');
            }
            $key = $this->spielplusOccurrenceKey(
                (string) ($occurrence['team_name'] ?? ''),
                (string) $occurrence['opponent'],
                $kickoffAt->format('Y-m-d'),
                $kickoff
            );
            $occurrenceIds[$key][] = (int) $occurrence['id'];
        }

        $notifications = $this->pdo->query(
            "SELECT id, team_name, opponent, game_date, game_start_time
             FROM spielplus_notifications
             WHERE occurrence_id IS NULL AND status = 'pending' AND message_type = 'create'"
        )->fetchAll();
        $update = $this->pdo->prepare(
            'UPDATE spielplus_notifications SET occurrence_id = :occurrence_id
             WHERE id = :id AND occurrence_id IS NULL'
        );
        foreach ($notifications as $notification) {
            $key = $this->spielplusOccurrenceKey(
                (string) ($notification['team_name'] ?? ''),
                (string) $notification['opponent'],
                (string) $notification['game_date'],
                substr((string) $notification['game_start_time'], 0, 5)
            );
            if (count($occurrenceIds[$key] ?? []) === 1) {
                $update->execute([
                    'occurrence_id' => $occurrenceIds[$key][0],
                    'id' => (int) $notification['id'],
                ]);
            }
        }
    }

    private function spielplusOccurrenceKey(string $team, string $opponent, string $date, string $kickoff): string
    {
        return implode("\0", [trim($team), trim($opponent), $date, $kickoff]);
    }

    public function createPushTables(): void
    {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS push_preferences (
                user_id BIGINT UNSIGNED NOT NULL,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                PRIMARY KEY (user_id),
                CONSTRAINT fk_push_preferences_user FOREIGN KEY (user_id)
                    REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS push_subscriptions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                endpoint TEXT NOT NULL,
                endpoint_hash BINARY(32) NOT NULL,
                public_key VARCHAR(255) NOT NULL,
                auth_token VARCHAR(255) NOT NULL,
                content_encoding VARCHAR(20) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_push_endpoint (endpoint_hash),
                KEY idx_push_subscriptions_user (user_id),
                CONSTRAINT fk_push_subscription_user FOREIGN KEY (user_id)
                    REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS push_deliveries (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                subscription_id BIGINT UNSIGNED NOT NULL,
                heading VARCHAR(255) NOT NULL,
                target_occurrence_id BIGINT UNSIGNED NULL,
                requires_action TINYINT(1) NOT NULL DEFAULT 0,
                expires_at DATETIME NOT NULL,
                next_attempt_at DATETIME NOT NULL,
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY idx_push_due (next_attempt_at),
                KEY idx_push_action (target_occurrence_id, requires_action),
                CONSTRAINT fk_push_delivery_subscription FOREIGN KEY (subscription_id)
                    REFERENCES push_subscriptions (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
    }

    public function addPushDeviceMetadata(): void
    {
        if (!$this->hasColumn('push_subscriptions', 'device_label')) {
            $this->pdo->exec(
                'ALTER TABLE push_subscriptions ADD COLUMN device_label VARCHAR(120) NULL,
                 ADD COLUMN registered_at DATETIME NULL'
            );
        }
    }

    public function addTeamMatchSettings(): void
    {
        if (!$this->hasColumn('teams', 'spielplus_matches')) {
            $this->pdo->exec(
                'ALTER TABLE teams ADD COLUMN spielplus_matches TINYINT(1) NOT NULL DEFAULT 0,
                 ADD COLUMN official_referee TINYINT(1) NOT NULL DEFAULT 0'
            );
        }
    }

    public function createBetaUsers(): void
    {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS beta_users (
                user_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (user_id),
                CONSTRAINT fk_beta_users_user FOREIGN KEY (user_id)
                    REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
    }

    public function createUserLoginActivity(): void
    {
        if (!$this->hasColumn('users', 'last_login_at')) {
            $this->pdo->exec('ALTER TABLE users ADD COLUMN last_login_at DATETIME NULL');
        }
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS user_login_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                logged_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_user_login_events_user_time (user_id, logged_at),
                KEY idx_user_login_events_logged_at (logged_at),
                CONSTRAINT fk_user_login_events_user FOREIGN KEY (user_id)
                    REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );
    }

    public function purgeExpiredUserLoginEvents(): int
    {
        if (!$this->hasTable('user_login_events')) {
            return 0;
        }

        $statement = $this->pdo->prepare(
            'DELETE FROM user_login_events WHERE logged_at < UTC_TIMESTAMP() - INTERVAL 7 DAY'
        );
        $statement->execute();
        return $statement->rowCount();
    }

    public function applyLegacySchemaMigration(): void
    {
        foreach ([
            ['users', 'is_initial_admin', 'TINYINT(1) NOT NULL DEFAULT 0'],
            ['users', 'booking_notifications_enabled', 'TINYINT(1) NOT NULL DEFAULT 1'],
            ['users', 'team_name', 'VARCHAR(120) NULL'],
            ['registration_requests', 'team_name', 'VARCHAR(120) NULL'],
            ['resources', 'is_booking_cabin', 'TINYINT(1) NOT NULL DEFAULT 0'],
            ['resources', 'is_booking_pitch', 'TINYINT(1) NOT NULL DEFAULT 0'],
            ['resources', 'is_standard_cabin', 'TINYINT(1) NOT NULL DEFAULT 1'],
            ['booking_occurrences', 'game_start_time', 'TIME NULL'],
            ['booking_occurrences', 'opponent', 'VARCHAR(120) NULL'],
            ['booking_occurrences', 'is_spielplus_import', 'TINYINT(1) NOT NULL DEFAULT 0'],
            ['booking_cabin_assignments', 'label', 'VARCHAR(500) NULL'],
        ] as [$table, $column, $definition]) {
            if ($this->hasTable($table) && !$this->hasColumn($table, $column)) {
                try {
                    $this->pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
                } catch (PDOException $exception) {
                    if (($exception->errorInfo[1] ?? null) !== 1060 || !$this->hasColumn($table, $column)) {
                        throw $exception;
                    }
                }
            }
        }

        if ($this->hasTable('booking_occurrences') && $this->hasColumn('booking_occurrences', 'game_start_time')) {
            $this->pdo->exec(
                "UPDATE booking_occurrences SET game_start_time = TIME(starts_at)
                 WHERE event_type = 'match' AND game_start_time IS NULL"
            );
        }

        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS registration_requests (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                email VARCHAR(254) NOT NULL,
                username VARCHAR(80) NOT NULL,
                name VARCHAR(241) NOT NULL,
                team_name VARCHAR(120) NULL,
                requested_role ENUM('manager', 'trainer') NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_registration_email (email),
                UNIQUE KEY uq_registration_username (username)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );

        $this->migrateNames();
        $this->migrateTeams();

        if ($this->hasTable('booking_occurrences')) {
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS spielplus_import_keys (
                    game_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    occurrence_id BIGINT UNSIGNED NOT NULL,
                    source_data JSON NULL,
                    PRIMARY KEY (game_key),
                    UNIQUE KEY uq_spielplus_occurrence (occurrence_id),
                    CONSTRAINT fk_spielplus_occurrence FOREIGN KEY (occurrence_id)
                        REFERENCES booking_occurrences (id) ON DELETE CASCADE
                ) ENGINE=InnoDB"
            );
            if (!$this->hasColumn('spielplus_import_keys', 'source_data')) {
                try {
                    $this->pdo->exec('ALTER TABLE spielplus_import_keys ADD COLUMN source_data JSON NULL');
                } catch (PDOException $exception) {
                    if (($exception->errorInfo[1] ?? null) !== 1060 || !$this->hasColumn('spielplus_import_keys', 'source_data')) {
                        throw $exception;
                    }
                }
            }
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS booking_change_requests (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    occurrence_id BIGINT UNSIGNED NULL,
                    requester_id BIGINT UNSIGNED NULL,
                    kind ENUM('change', 'cancel') NOT NULL,
                    scope ENUM('one', 'future', 'all') NOT NULL,
                    payload JSON NOT NULL,
                    snapshot JSON NOT NULL,
                    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
                    rejection_reason VARCHAR(500) NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_change_request_occurrence (occurrence_id),
                    KEY idx_change_request_status (status, updated_at),
                    KEY idx_change_request_requester (requester_id),
                    CONSTRAINT fk_change_request_occurrence FOREIGN KEY (occurrence_id)
                        REFERENCES booking_occurrences (id) ON DELETE SET NULL,
                    CONSTRAINT fk_change_request_requester FOREIGN KEY (requester_id)
                        REFERENCES users (id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
            );
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS booking_notifications (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    recipient_id BIGINT UNSIGNED NOT NULL,
                    recipient_email VARCHAR(254) NOT NULL,
                    recipient_name VARCHAR(241) NOT NULL,
                    subject VARCHAR(254) NOT NULL,
                    heading VARCHAR(160) NOT NULL,
                    icon VARCHAR(20) NOT NULL,
                    body TEXT NOT NULL,
                    impact_at DATETIME NOT NULL,
                    digest_at DATETIME NOT NULL,
                    target_occurrence_id BIGINT UNSIGNED NULL,
                    requires_action TINYINT(1) NOT NULL DEFAULT 0,
                    status ENUM('pending', 'sending', 'sent', 'cancelled') NOT NULL DEFAULT 'pending',
                    attempts INT UNSIGNED NOT NULL DEFAULT 0,
                    next_attempt_at DATETIME NOT NULL,
                    claimed_at DATETIME NULL,
                    last_error VARCHAR(1000) NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    sent_at DATETIME NULL,
                    PRIMARY KEY (id),
                    KEY idx_booking_notifications_delivery (status, impact_at, next_attempt_at),
                    KEY idx_booking_notifications_recipient (recipient_id, status, digest_at),
                    CONSTRAINT fk_booking_notifications_recipient FOREIGN KEY (recipient_id)
                        REFERENCES users (id) ON DELETE CASCADE,
                    CONSTRAINT fk_booking_notifications_occurrence FOREIGN KEY (target_occurrence_id)
                        REFERENCES booking_occurrences (id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
            );
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS booking_notification_digest_runs (
                    recipient_id BIGINT UNSIGNED NOT NULL,
                    digest_date DATE NOT NULL,
                    status ENUM('pending', 'sending', 'sent') NOT NULL DEFAULT 'sending',
                    claimed_at DATETIME NULL,
                    next_attempt_at DATETIME NOT NULL,
                    last_error VARCHAR(1000) NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    sent_at DATETIME NULL,
                    PRIMARY KEY (recipient_id, digest_date),
                    KEY idx_notification_digest_delivery (status, next_attempt_at),
                    CONSTRAINT fk_notification_digest_recipient FOREIGN KEY (recipient_id)
                        REFERENCES users (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
            );
            if (!$this->hasColumn('booking_notifications', 'requires_action')) {
                $this->pdo->exec(
                    'ALTER TABLE booking_notifications
                     ADD COLUMN requires_action TINYINT(1) NOT NULL DEFAULT 0 AFTER target_occurrence_id'
                );
            }
            $notificationStatus = $this->pdo->prepare(
                "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'booking_notifications' AND COLUMN_NAME = 'status'"
            );
            $notificationStatus->execute();
            if (!str_contains((string) $notificationStatus->fetchColumn(), "'cancelled'")) {
                $this->pdo->exec(
                    "ALTER TABLE booking_notifications
                     MODIFY status ENUM('pending', 'sending', 'sent', 'cancelled')
                     NOT NULL DEFAULT 'pending'"
                );
            }
            $this->pdo->exec(
                "UPDATE booking_notifications SET status = 'cancelled', claimed_at = NULL
                 WHERE target_occurrence_id IS NULL AND requires_action = 1
                   AND heading IN ('Neue Änderungsanfrage', 'Änderungsanfrage geändert',
                                   'Neue Stornierungsanfrage', 'Stornierungsanfrage geändert')
                   AND status IN ('pending', 'sending')"
            );
        }

        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS registration_access_tokens (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                token_hash CHAR(64) NOT NULL,
                expires_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_registration_access_tokens_hash (token_hash),
                KEY idx_registration_access_tokens_expiry (expires_at),
                CONSTRAINT fk_registration_access_tokens_user FOREIGN KEY (user_id)
                    REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );

        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS booking_access_tokens (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                target_occurrence_id BIGINT UNSIGNED NULL,
                token_hash CHAR(64) NOT NULL,
                expires_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_booking_access_tokens_hash (token_hash),
                KEY idx_booking_access_tokens_user (user_id),
                KEY idx_booking_access_tokens_expiry (expires_at),
                CONSTRAINT fk_booking_access_tokens_user FOREIGN KEY (user_id)
                    REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"
        );

        if (!$this->hasColumn('booking_types', 'trainer_requestable')) {
            $addedColumn = false;
            try {
                $this->pdo->exec(
                    'ALTER TABLE booking_types
                     ADD COLUMN trainer_requestable TINYINT(1) NOT NULL DEFAULT 1'
                );
                $addedColumn = true;
            } catch (PDOException $exception) {
                if (($exception->errorInfo[1] ?? null) !== 1060
                    || !$this->hasColumn('booking_types', 'trainer_requestable')) {
                    throw $exception;
                }

            }
            if ($addedColumn) {
                $this->pdo->exec(
                    "UPDATE booking_types SET trainer_requestable = 0 WHERE code = 'external'"
                );
            }
        }

        if ($this->hasTable('booking_occurrences')) {
            foreach (['source_key', 'destination', 'purpose', 'driver_name'] as $column) {
                if (!$this->hasColumn('booking_occurrences', $column)) {
                    continue;
                }
                try {
                    $this->pdo->exec('ALTER TABLE booking_occurrences DROP COLUMN `' . $column . '`');
                } catch (PDOException $exception) {
                    if (($exception->errorInfo[1] ?? null) !== 1091
                        || $this->hasColumn('booking_occurrences', $column)) {
                        throw $exception;
                    }
                }
            }

        }

    }

    private function migrateNames(): void
    {
        if (!$this->hasColumn('users', 'first_name') && !$this->hasColumn('registration_requests', 'first_name')) {
            return;
        }

        $lockName = 'vflbuchung_names_' . substr(hash('sha256', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 40);
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 30)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Die Umstellung der Namen konnte nicht gesperrt werden.');
        }
        try {
            foreach (['users', 'registration_requests'] as $table) {
                if (!$this->hasColumn($table, 'first_name')) {
                    continue;
                }
                $this->pdo->exec("ALTER TABLE `$table` MODIFY COLUMN first_name VARCHAR(241) NOT NULL");
                $this->pdo->exec("UPDATE `$table` SET first_name = TRIM(CONCAT(first_name, ' ', last_name)), last_name = '' WHERE last_name <> ''");
                $this->pdo->exec("ALTER TABLE `$table` CHANGE COLUMN first_name name VARCHAR(241) NOT NULL, DROP COLUMN last_name");
            }
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }

    private function migrateTeams(): void
    {
        $teamsExisted = $this->hasTable('teams');
        $hasSortOrder = $teamsExisted && $this->hasColumn('teams', 'sort_order');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS teams (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                name VARCHAR(120) NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                PRIMARY KEY (id), UNIQUE KEY uq_teams_name (name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci'
        );
        if ($teamsExisted && !$hasSortOrder) {
            $this->pdo->exec('ALTER TABLE teams ADD COLUMN sort_order INT NOT NULL DEFAULT 0');
            $this->pdo->exec('SET @team_sort_order := -1');
            $this->pdo->exec(
                'UPDATE teams SET sort_order = (@team_sort_order := @team_sort_order + 1) ORDER BY name, id'
            );
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS user_teams (
                user_id BIGINT UNSIGNED NOT NULL, team_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (user_id, team_id),
                CONSTRAINT fk_user_teams_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT fk_user_teams_team FOREIGN KEY (team_id) REFERENCES teams (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS registration_request_teams (
                request_id BIGINT UNSIGNED NOT NULL, team_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (request_id, team_id),
                CONSTRAINT fk_registration_teams_request FOREIGN KEY (request_id) REFERENCES registration_requests (id) ON DELETE CASCADE,
                CONSTRAINT fk_registration_teams_team FOREIGN KEY (team_id) REFERENCES teams (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci'
        );
        if (!$this->hasTable('app_settings')) {
            return;
        }
        $lockName = 'vflbuchung_teams_' . substr(hash('sha256', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 40);
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 30)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Die Umstellung der Mannschaften konnte nicht gesperrt werden.');
        }
        try {
            $done = $this->pdo->query("SELECT 1 FROM app_settings WHERE setting_key = 'teams_migrated'")->fetchColumn();
            if ($done === false) {
                $this->pdo->beginTransaction();
                try {
                    $this->pdo->exec("INSERT IGNORE INTO teams (name) SELECT DISTINCT TRIM(team_name) FROM users WHERE TRIM(COALESCE(team_name, '')) <> ''");
                    $this->pdo->exec("INSERT IGNORE INTO teams (name) SELECT DISTINCT TRIM(team_name) FROM registration_requests WHERE TRIM(COALESCE(team_name, '')) <> ''");
                $this->pdo->exec('SET @team_sort_order := -1');
                $this->pdo->exec(
                    'UPDATE teams SET sort_order = (@team_sort_order := @team_sort_order + 1) ORDER BY name, id'
                );
                    $this->pdo->exec("INSERT IGNORE INTO user_teams (user_id, team_id) SELECT u.id, t.id FROM users u JOIN teams t ON t.name = TRIM(u.team_name) WHERE TRIM(COALESCE(u.team_name, '')) <> ''");
                    $this->pdo->exec("INSERT IGNORE INTO registration_request_teams (request_id, team_id) SELECT r.id, t.id FROM registration_requests r JOIN teams t ON t.name = TRIM(r.team_name) WHERE TRIM(COALESCE(r.team_name, '')) <> ''");
                    $this->pdo->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('teams_migrated', '1')");
                    $this->pdo->commit();
                } catch (\Throwable $exception) {
                    $this->pdo->rollBack();
                    throw $exception;
                }
            }
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }

    public function initialize(bool $recreate): void
    {
        if ($recreate) {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            try {
                foreach (self::DROP_ORDER as $table) {
                    $this->pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
                }
            } finally {
                $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
        }

        $this->migrate();
        $this->executeSqlFile($this->databaseDirectory . '/install.sql');
        $this->migrate();
        $this->executeSqlFile($this->databaseDirectory . '/seed_resources.sql');
    }

    public function seedExampleBookings(): array
    {
        $sql = file_get_contents($this->databaseDirectory . '/seed_example_bookings.sql');
        if ($sql === false) {
            throw new RuntimeException('Die Beispieldaten konnten nicht gelesen werden.');
        }

        $sections = preg_split('/^DELIMITER[^\r\n]*\r?$/m', $sql);
        if (!is_array($sections) || count($sections) !== 3) {
            throw new RuntimeException('Das Skript für die Beispieldaten hat ein ungültiges Format.');
        }
        $createProcedure = preg_replace('/\$\$\s*$/', '', trim($sections[1]));
        if (!is_string($createProcedure) || $createProcedure === '') {
            throw new RuntimeException('Das Skript für die Beispieldaten enthält keine Importprozedur.');
        }

        $this->pdo->exec('DROP PROCEDURE IF EXISTS ' . self::EXAMPLE_BOOKINGS_PROCEDURE);
        try {
            $this->pdo->exec($createProcedure);
            $statement = $this->pdo->query('CALL ' . self::EXAMPLE_BOOKINGS_PROCEDURE . '()');
            if ($statement === false) {
                throw new RuntimeException('Der Import der Beispieldaten lieferte kein Ergebnis.');
            }
            $summary = $statement->fetch(PDO::FETCH_ASSOC);
            while ($statement->nextRowset()) {
                $statement->fetchAll();
            }
            $statement->closeCursor();
        } catch (PDOException $exception) {
            if (($exception->errorInfo[0] ?? null) === '45000'
                && is_string($exception->errorInfo[2] ?? null)) {
                throw new RuntimeException($exception->errorInfo[2], 0, $exception);
            }
            throw $exception;
        } finally {
            $this->pdo->exec('DROP PROCEDURE IF EXISTS ' . self::EXAMPLE_BOOKINGS_PROCEDURE);
        }

        if (!is_array($summary) || !isset($summary['planned_bookings'], $summary['inserted_bookings'])) {
            throw new RuntimeException('Der Import der Beispieldaten lieferte eine ungültige Zusammenfassung.');
        }
        return [
            'planned_bookings' => (int) $summary['planned_bookings'],
            'inserted_bookings' => (int) $summary['inserted_bookings'],
        ];
    }

    private function hasColumn(string $table, string $column): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name
             AND COLUMN_NAME = :column_name'
        );
        $statement->execute(['table_name' => $table, 'column_name' => $column]);

        return $statement->fetchColumn() !== false;
    }

    private function executeSqlFile(string $path): void
    {
        $sql = file_get_contents($path);
        if ($sql === false) {
            throw new RuntimeException('Die Datenbankdatei konnte nicht gelesen werden: ' . basename($path));
        }

        foreach (explode(';', $sql) as $statement) {
            if (trim($statement) !== '') {
                $this->pdo->exec($statement);
            }
        }
    }
}
