<?php
declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

final class UserService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly MailSender $mailer,
        private readonly Config $config
    ) {
    }

    public function invite(
        string $email,
        string $username,
        string $name,
        string $role,
        string $teamName = '',
        ?array $teamIds = null,
        bool $bookingNotificationsEnabled = true
    ): void
    {
        if (!in_array($role, ['admin', 'manager', 'trainer'], true)) {
            throw new RuntimeException('Diese Rolle kann nicht eingeladen werden.');
        }

        $email = AuthService::normalizeEmail($email);
        $username = AuthService::normalizeUsername($username);
        $name = AuthService::validateName($name);
        $teamName = AuthService::validateOptionalTeamName($teamName);
        $token = Security::randomToken();

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $statement = $this->pdo->prepare(
                "INSERT INTO users (email, username, name, team_name, role, status, invite_token_hash, invite_expires_at, booking_notifications_enabled)
                 VALUES (:email, :username, :name, :team_name, :role, 'invited', :token_hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 DAY), :notifications)"
            );
            $statement->execute([
                'email' => $email,
                'username' => $username,
                'name' => $name,
                'team_name' => $teamName,
                'role' => $role,
                'token_hash' => Security::tokenHash($token),
                'notifications' => (int) $bookingNotificationsEnabled,
            ]);

            $userId = (int) $this->pdo->lastInsertId();
            if ($teamIds !== null) {
                (new TeamService($this->pdo))->setUserTeams($userId, $teamIds);
            } elseif ($teamName !== null) {
                $team = $this->pdo->prepare('SELECT id FROM teams WHERE name = ?');
                $team->execute([$teamName]);
                $teamId = $team->fetchColumn();
                if ($teamId !== false) {
                    (new TeamService($this->pdo))->setUserTeams($userId, [(int) $teamId]);
                }
            }

            $this->sendInvitation($email, $username, $name, $token, false);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (\PDOException $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception->getCode() === '23000') {
                throw new RuntimeException('Diese E-Mail-Adresse oder dieser Benutzername ist bereits vergeben.', 0, $exception);
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function sendInvitation(string $email, string $username, string $name, string $token, bool $updated): void
    {
        $url = rtrim($this->config->get('APP_URL'), '/') . '/?page=invite&token=' . rawurlencode($token);
        $heading = $updated ? 'Aktualisierte Einladung' : 'Einladung';
        $subject = $updated ? 'Aktualisierte Einladung zur Platz- und Busbelegung - VfL Kaufering' : $heading;
        $this->mailer->send(
            $email,
            $subject,
            Mailer::header($heading, 'invitation')
            . '<tr><td style="padding:28px 32px"><p style="font-size:16px;margin:0 0 20px">Hallo '
            . Security::escape($name) . ',</p>'
            . Mailer::card('richte dein Konto über den folgenden Link ein.', [
                ['Benutzername', $username],
                ['Gültigkeit', 'Der Einladungslink ist 5 Tage gültig und kann nur einmal verwendet werden.'],
            ], $url, 'Konto einrichten', true)
            . '</td></tr>' . Mailer::footer(),
            "Hallo {$name},\n\nrichte dein Konto über diesen Link ein (5 Tage gültig, einmal verwendbar):\n{$url}\n\n"
            . "Dein Benutzername lautet: {$username}"
        );
    }

    public function register(string $email, string $username, string $name, string $teamName = '', ?array $teamIds = null): array
    {
        $email = AuthService::normalizeEmail($email);
        $username = AuthService::normalizeUsername($username);
        $name = AuthService::validateName($name);
        $teamName = AuthService::validateOptionalTeamName($teamName);
        $existing = $this->pdo->prepare('SELECT 1 FROM users WHERE email = :email OR username = :username LIMIT 1');
        $existing->execute(['email' => $email, 'username' => $username]);
        if ($existing->fetchColumn() !== false) {
            throw new RuntimeException('Diese E-Mail-Adresse oder dieser Benutzername ist bereits vergeben.');
        }
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                'INSERT INTO registration_requests (email, username, name, team_name, requested_role)
                 VALUES (:email, :username, :name, :team_name, \'trainer\')'
            );
            $statement->execute([
                'email' => $email, 'username' => $username, 'name' => $name, 'team_name' => $teamName,
            ]);
            if ($teamIds !== null) {
                (new TeamService($this->pdo))->setRegistrationTeams((int) $this->pdo->lastInsertId(), $teamIds);
            }
            $this->pdo->commit();
        } catch (\PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception->getCode() === '23000') {
                throw new RuntimeException('Für diese E-Mail-Adresse oder diesen Benutzernamen liegt bereits eine Registrierung vor.', 0, $exception);
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        try {
            $admins = $this->pdo->query(
                "SELECT id, email, name FROM users WHERE role = 'admin' AND status = 'active'"
            )->fetchAll();
        } catch (\PDOException $exception) {
            error_log('Registration notification lookup failed: ' . $exception->getMessage());
            return ['Die Administratoren konnten nicht ermittelt werden.'];
        }
        $errors = [];
        if ($admins === []) {
            error_log('Registration notification failed: no active administrator found.');
            $errors[] = 'Es ist kein aktiver Administrator vorhanden.';
        }
        foreach ($admins as $admin) {
            if ($admin['email'] === null || trim((string) $admin['email']) === '') {
                error_log('Registration notification failed: an active administrator has no email address.');
                $errors[] = 'Für ein Administratorkonto ist keine E-Mail-Adresse hinterlegt.';
                continue;
            }
            try {
                $token = Security::randomToken();
                $this->pdo->exec('DELETE FROM registration_access_tokens WHERE expires_at <= UTC_TIMESTAMP()');
                $this->pdo->prepare(
                    'INSERT INTO registration_access_tokens (user_id, token_hash, expires_at)
                     VALUES (:user_id, :token_hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 DAY))'
                )->execute(['user_id' => $admin['id'], 'token_hash' => Security::tokenHash($token)]);
                $url = rtrim($this->config->get('APP_URL'), '/') . '/?page=registration-access&token=' . rawurlencode($token);
                $adminName = (string) $admin['name'];
                $this->mailer->send(
                    (string) $admin['email'],
                    'Neue Registrierungsanfrage',
                    Mailer::header('Neue Registrierungsanfrage', 'registration')
                    . '<tr><td style="padding:28px 32px"><p style="font-size:16px;margin:0 0 20px">Hallo '
                    . Security::escape($adminName) . ',</p>'
                    . Mailer::card('eine neue Registrierungsanfrage wartet auf Bearbeitung.', [
                        ['Name', $name], ['E-Mail', $email], ['Benutzername', $username],
                        ['Gültigkeit', 'Der Link ist 5 Tage gültig. Die Anmeldung erfolgt wie gewohnt.'],
                    ], $url, 'Registrierungen bearbeiten', true)
                    . '</td></tr>' . Mailer::footer(),
                    "Hallo {$adminName},\n\neine neue Registrierungsanfrage wartet auf Bearbeitung.\n\nName: {$name}\nE-Mail: {$email}"
                    . "\nBenutzername: {$username}\n\nDer Link ist 5 Tage gültig. Die Anmeldung erfolgt wie gewohnt."
                    . "\nRegistrierungen bearbeiten: {$url}"
                );
            } catch (RuntimeException $exception) {
                error_log('Registration notification failed: ' . $exception->getMessage());
                $errors[] = 'Eine Benachrichtigung konnte nicht versendet werden.';
            }
        }
        return $errors;
    }

    public function registrations(): array
    {
        return $this->pdo->query(
            "SELECT r.id, r.email, r.username, r.name, r.requested_role, r.created_at,
                    GROUP_CONCAT(t.name ORDER BY t.sort_order, t.id SEPARATOR ', ') AS team_name
             FROM registration_requests r
             LEFT JOIN registration_request_teams rt ON rt.request_id = r.id
             LEFT JOIN teams t ON t.id = rt.team_id
             GROUP BY r.id ORDER BY r.created_at, r.id"
        )->fetchAll();
    }

    public function registrationUsernameSuggestions(string $username): array
    {
        $username = mb_strtolower(trim($username));
        if (!preg_match('/\A[a-z0-9][a-z0-9._-]{2,79}\z/', $username)) {
            return [];
        }
        $query = $this->pdo->prepare(
            'SELECT 1 FROM users WHERE username = :user_name
             UNION ALL SELECT 1 FROM registration_requests WHERE username = :request_name LIMIT 1'
        );
        $isTaken = static function (string $name) use ($query): bool {
            $query->execute(['user_name' => $name, 'request_name' => $name]);
            return $query->fetchColumn() !== false;
        };
        if (!$isTaken($username)) {
            return [];
        }
        $suggestions = [];
        for ($number = 1; $number <= 1000 && count($suggestions) < 3; $number++) {
            $suffix = (string) $number;
            $candidate = substr($username, 0, 80 - strlen($suffix)) . $suffix;
            if (!$isTaken($candidate)) {
                $suggestions[] = $candidate;
            }
        }
        if (count($suggestions) < 3) {
            throw new RuntimeException('Es konnten keine Benutzernamen-Vorschläge erstellt werden. Bitte wähle einen anderen Benutzernamen.');
        }
        return $suggestions;
    }

    public function approveRegistration(int $id, string $role, array $actor): void
    {
        $allowed = match ($actor['role'] ?? '') {
            'admin' => ['trainer', 'manager', 'admin'],
            'manager' => ['trainer', 'manager'],
            default => [],
        };
        if (!in_array($role, $allowed, true)) {
            throw new RuntimeException('Diese Rolle darfst du nicht freigeben.');
        }
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('SELECT * FROM registration_requests WHERE id = :id FOR UPDATE');
            $statement->execute(['id' => $id]);
            $request = $statement->fetch();
            if ($request === false) {
                throw new RuntimeException('Die Registrierung wurde bereits bearbeitet oder nicht gefunden.');
            }
            $teamStatement = $this->pdo->prepare('SELECT team_id FROM registration_request_teams WHERE request_id = ?');
            $teamStatement->execute([$id]);
            $teamIds = $teamStatement->fetchAll(PDO::FETCH_COLUMN);
            $this->invite(
                $request['email'],
                $request['username'],
                $request['name'],
                $role,
                (string) ($request['team_name'] ?? ''),
                $teamIds
            );
            $this->pdo->prepare('DELETE FROM registration_requests WHERE id = :id')->execute(['id' => $id]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function rejectRegistration(int $id): void
    {
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('SELECT * FROM registration_requests WHERE id = :id FOR UPDATE');
            $statement->execute(['id' => $id]);
            $request = $statement->fetch();
            if ($request === false) {
                throw new RuntimeException('Die Registrierung wurde bereits bearbeitet oder nicht gefunden.');
            }

            $name = $request['name'];
            $this->mailer->send(
                $request['email'],
                'Deine Registrierungsanfrage',
                Mailer::header('Registrierungsanfrage abgelehnt', 'registration')
                . '<tr><td style="padding:28px 32px"><p style="font-size:16px;margin:0 0 20px">Hallo '
                . Security::escape($name) . ',</p>'
                . Mailer::card('deine Registrierungsanfrage wurde leider abgelehnt. Bei Fragen wende dich bitte an einen Verwalter oder Admin.')
                . '</td></tr>' . Mailer::footer(),
                "Hallo {$name},\n\ndeine Registrierungsanfrage wurde leider abgelehnt. "
                . 'Bei Fragen wende dich bitte an einen Verwalter oder Admin.'
            );
            $this->pdo->prepare('DELETE FROM registration_requests WHERE id = :id')->execute(['id' => $id]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function createWithoutEmail(
        string $username,
        string $name,
        string $role,
        string $password,
        string $passwordConfirmation,
        string $teamName = '',
        ?array $teamIds = null,
        bool $bookingNotificationsEnabled = true
    ): void {
        if (!in_array($role, ['admin', 'manager', 'trainer'], true)) {
            throw new RuntimeException('Diese Rolle kann nicht angelegt werden.');
        }

        $username = AuthService::normalizeUsername($username);
        $name = AuthService::validateName($name);
        $teamName = AuthService::validateOptionalTeamName($teamName);
        AuthService::validatePassword($password);
        if (!hash_equals($password, $passwordConfirmation)) {
            throw new RuntimeException('Die Passwörter stimmen nicht überein.');
        }

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                "INSERT INTO users (email, username, name, team_name, password_hash, role, status, booking_notifications_enabled)
                 VALUES (NULL, :username, :name, :team_name, :password_hash, :role, 'active', :notifications)"
            );
            $statement->execute([
                'username' => $username,
                'name' => $name,
                'team_name' => $teamName,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => $role,
                'notifications' => (int) $bookingNotificationsEnabled,
            ]);
            if ($teamIds !== null) {
                (new TeamService($this->pdo))->setUserTeams((int) $this->pdo->lastInsertId(), $teamIds);
            }
            $this->pdo->commit();
        } catch (\PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception->getCode() === '23000') {
                throw new RuntimeException('Dieser Benutzername ist bereits vergeben.', 0, $exception);
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function acceptInvitation(string $token, string $password): int
    {
        AuthService::validatePassword($password);
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                "SELECT id FROM users
                 WHERE invite_token_hash = :token_hash
                   AND status = 'invited'
                   AND invite_expires_at > UTC_TIMESTAMP()
                 LIMIT 1 FOR UPDATE"
            );
            $statement->execute(['token_hash' => Security::tokenHash($token)]);
            $id = $statement->fetchColumn();
            if ($id === false) {
                throw new RuntimeException('Der Einladungslink ist ungültig oder abgelaufen.');
            }

            $update = $this->pdo->prepare(
                "UPDATE users
                 SET password_hash = :password_hash, status = 'active',
                     invite_token_hash = NULL, invite_expires_at = NULL
                 WHERE id = :id"
            );
            $update->execute([
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'id' => $id,
            ]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        return (int) $id;
    }

    public function requestPasswordReset(string $email): void
    {
        $email = AuthService::normalizeEmail($email);
        $statement = $this->pdo->prepare(
            "SELECT id, name FROM users WHERE email = :email AND status = 'active' LIMIT 1"
        );
        $statement->execute(['email' => $email]);
        $user = $statement->fetch();
        if ($user === false) {
            return;
        }

        $token = Security::randomToken();
        $this->pdo->prepare('DELETE FROM password_resets WHERE user_id = :user_id')
            ->execute(['user_id' => $user['id']]);
        $this->pdo->prepare(
            'INSERT INTO password_resets (user_id, token_hash, expires_at)
             VALUES (:user_id, :token_hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 DAY))'
        )->execute([
            'user_id' => $user['id'],
            'token_hash' => Security::tokenHash($token),
        ]);

        $url = rtrim($this->config->get('APP_URL'), '/') . '/?page=reset&token=' . rawurlencode($token);
        $name = (string) $user['name'];
        $this->mailer->send(
            $email,
            'Passwort zurücksetzen',
            Mailer::header('Passwort zurücksetzen', 'password')
            . '<tr><td style="padding:28px 32px"><p style="font-size:16px;margin:0 0 20px">Hallo ' . Security::escape($name) . ',</p>'
            . Mailer::card('über den folgenden Link kannst du ein neues Passwort festlegen.', [
                ['Gültigkeit', 'Der Link ist 5 Tage gültig und kann nur einmal verwendet werden.'],
                ['Hinweis', 'Wenn du das Zurücksetzen nicht angefordert hast, kannst du diese E-Mail ignorieren.'],
            ], $url, 'Passwort zurücksetzen', true)
            . '</td></tr>' . Mailer::footer(),
            "Hallo {$name},\n\nsetze dein Passwort über diesen Link zurück (5 Tage gültig, einmal verwendbar):\n{$url}"
            . "\n\nWenn du das Zurücksetzen nicht angefordert hast, kannst du diese E-Mail ignorieren."
        );
    }

    public function resetPassword(string $token, string $password): int
    {
        AuthService::validatePassword($password);
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                "SELECT r.id, r.user_id FROM password_resets r
                 JOIN users u ON u.id = r.user_id AND u.status = 'active'
                 WHERE r.token_hash = :token_hash AND r.expires_at > UTC_TIMESTAMP()
                 LIMIT 1 FOR UPDATE"
            );
            $statement->execute(['token_hash' => Security::tokenHash($token)]);
            $reset = $statement->fetch();
            if ($reset === false) {
                throw new RuntimeException('Der Link zum Zurücksetzen ist ungültig oder abgelaufen.');
            }

            $this->pdo->prepare(
                'UPDATE users SET password_hash = :password_hash WHERE id = :user_id AND status = \'active\''
            )->execute([
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'user_id' => $reset['user_id'],
            ]);
            $this->pdo->prepare('DELETE FROM password_resets WHERE user_id = :user_id')
                ->execute(['user_id' => $reset['user_id']]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        return (int) $reset['user_id'];
    }

    public function all(): array
    {
        $loginActivityAvailable = (new DatabaseSetup($this->pdo))->hasTable('user_login_events');
        $loginActivityColumn = $loginActivityAvailable
            ? 'u.last_login_at'
            : 'NULL AS last_login_at';
        $users = $this->pdo->query(
            "SELECT u.id, u.email, u.username, u.name, u.team_name, u.role, u.status, u.created_at,
                    u.booking_notifications_enabled, COALESCE(p.enabled, 1) AS push_notifications_enabled,
                    (b.user_id IS NOT NULL) AS is_beta_user,
                    u.password_hash IS NOT NULL AS has_password,
                    {$loginActivityColumn}
             FROM users u LEFT JOIN push_preferences p ON p.user_id = u.id
             LEFT JOIN beta_users b ON b.user_id = u.id
             WHERE u.is_initial_admin = 0 ORDER BY u.name, u.id"
        )->fetchAll();
        $assignments = (new TeamService($this->pdo))->assignments();
        $byUser = [];
        foreach ($assignments as $assignment) {
            $byUser[(int) $assignment['id']][] = (int) $assignment['team_id'];
        }
        $teams = [];
        foreach ((new TeamService($this->pdo))->all(true) as $team) {
            $teams[(int) $team['id']] = $team['name'];
        }
        foreach ($users as &$user) {
            $user['team_ids'] = $byUser[(int) $user['id']] ?? [];
            $user['team_name'] = implode(', ', array_map(static fn(int $id): string => $teams[$id], $user['team_ids']));
            $user['login_activity_available'] = $loginActivityAvailable;
        }
        return $users;
    }

    public function updateDetails(
        int $id,
        string $email,
        string $name,
        string $role,
        string $status,
        int $actorId,
        string $teamName = '',
        ?array $teamIds = null,
        ?bool $bookingNotificationsEnabled = null,
        ?bool $pushNotificationsEnabled = null,
        ?bool $isBetaUser = null
    ): void {
        if (!in_array($role, ['admin', 'manager', 'trainer'], true)) {
            throw new RuntimeException('Rolle ungültig.');
        }
        if (!in_array($status, ['invited', 'active', 'inactive'], true)) {
            throw new RuntimeException('Kontostatus ungültig.');
        }
        if ($id === $actorId && $status === 'inactive') {
            throw new RuntimeException('Du kannst dein eigenes Benutzerkonto nicht deaktivieren.');
        }
        if ($id === $actorId && $role !== 'admin') {
            throw new RuntimeException('Du kannst deine eigene Administratorrolle nicht ändern.');
        }

        $email = AuthService::normalizeOptionalEmail($email);
        $name = AuthService::validateName($name);
        $teamName = AuthService::validateOptionalTeamName($teamName);

        $this->pdo->beginTransaction();
        try {
            $target = $this->pdo->prepare(
                'SELECT id, email, username, role, status, password_hash
                 FROM users WHERE id = :id FOR UPDATE'
            );
            $target->execute(['id' => $id]);
            $user = $target->fetch();
            if ($user === false) {
                throw new RuntimeException('Der Benutzer wurde nicht gefunden.');
            }

            if (($user['status'] === 'invited' && $status === 'active')
                || ($user['status'] !== 'invited' && $status === 'invited')) {
                throw new RuntimeException('Der Kontostatus kann nur über den Einladungs- oder Passwortablauf geändert werden.');
            }
            if ($status === 'active' && $user['password_hash'] === null) {
                throw new RuntimeException('Für die Aktivierung muss zuerst ein Passwort festgelegt werden.');
            }

            if ($user['role'] === 'admin' && $user['status'] === 'active'
                && ($role !== 'admin' || $status !== 'active')) {
                $admins = $this->pdo->query(
                    "SELECT id FROM users WHERE role = 'admin' AND status = 'active' FOR UPDATE"
                )->fetchAll();
                if (count($admins) <= 1) {
                    throw new RuntimeException('Der letzte aktive Administrator kann nicht herabgestuft oder deaktiviert werden.');
                }
            }

            $refreshInvitation = $user['status'] === 'invited'
                && $status === 'invited'
                && $email !== ($user['email'] === null ? null : (string) $user['email']);
            if ($status === 'invited' && $email === null) {
                throw new RuntimeException('Eingeladene Benutzer benötigen eine E-Mail-Adresse.');
            }

            $parameters = [
                'email' => $email,
                'name' => $name,
                'team_name' => $teamName,
                'role' => $role,
                'status' => $status,
                'id' => $id,
            ];
            if ($refreshInvitation) {
                $token = Security::randomToken();
                $statement = $this->pdo->prepare(
                    'UPDATE users
                     SET email = :email, name = :name, team_name = :team_name,
                         role = :role, status = :status, invite_token_hash = :token_hash,
                         invite_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 DAY)
                     WHERE id = :id'
                );
                $parameters['token_hash'] = Security::tokenHash($token);
                $statement->execute($parameters);

                $this->sendInvitation($email, (string) $user['username'], $name, $token, true);
            } else {
                $statement = $this->pdo->prepare(
                    "UPDATE users
                     SET email = :email, name = :name, team_name = :team_name,
                         role = :role, status = :status,
                         invite_token_hash = CASE WHEN :invite_status = 'inactive' THEN NULL ELSE invite_token_hash END,
                         invite_expires_at = CASE WHEN :invite_expiry_status = 'inactive' THEN NULL ELSE invite_expires_at END
                     WHERE id = :id"
                );
                $parameters['invite_status'] = $status;
                $parameters['invite_expiry_status'] = $status;
                $statement->execute($parameters);
            }

            if ($teamIds !== null) {
                (new TeamService($this->pdo))->setUserTeams($id, $teamIds);
            }
            if ($bookingNotificationsEnabled !== null) {
                $this->setBookingNotifications($id, $bookingNotificationsEnabled);
            }
            if ($pushNotificationsEnabled !== null) {
                $this->setPushNotifications($id, $pushNotificationsEnabled);
            }
            if ($isBetaUser !== null) {
                if ($isBetaUser) {
                    $this->pdo->prepare('INSERT IGNORE INTO beta_users (user_id) VALUES (:id)')->execute(['id' => $id]);
                } else {
                    $this->pdo->prepare('DELETE FROM beta_users WHERE user_id = :id')->execute(['id' => $id]);
                    $this->pdo->prepare(
                        'DELETE d FROM push_deliveries d JOIN push_subscriptions s ON s.id = d.subscription_id
                         WHERE s.user_id = :id'
                    )->execute(['id' => $id]);
                }
            }
            $this->pdo->commit();
        } catch (\PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception->getCode() === '23000') {
                throw new RuntimeException('Diese E-Mail-Adresse ist bereits vergeben.', 0, $exception);
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function updateOwnProfile(int $userId, string $email, string $name, string $teamName = '', ?array $teamIds = null, ?bool $bookingNotificationsEnabled = null): void
    {
        $email = AuthService::normalizeOptionalEmail($email);
        $name = AuthService::validateName($name);
        $teamName = AuthService::validateOptionalTeamName($teamName);

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                "UPDATE users
                 SET email = :email, name = :name, team_name = :team_name
                 WHERE id = :id AND status = 'active'"
            );
            $statement->execute([
                'email' => $email,
                'name' => $name,
                'team_name' => $teamName,
                'id' => $userId,
            ]);
            if ($teamIds !== null) {
                (new TeamService($this->pdo))->setUserTeams($userId, $teamIds);
            }
            if ($bookingNotificationsEnabled !== null) {
                $this->setBookingNotifications($userId, $bookingNotificationsEnabled);
            }
            $this->pdo->commit();
        } catch (\PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception->getCode() === '23000') {
                throw new RuntimeException('Diese E-Mail-Adresse ist bereits vergeben.', 0, $exception);
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function updateOwnPushNotifications(int $userId, bool $enabled): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->setPushNotifications($userId, $enabled);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function setBookingNotifications(int $userId, bool $enabled): void
    {
        $this->pdo->prepare('UPDATE users SET booking_notifications_enabled = :enabled WHERE id = :id')
            ->execute(['enabled' => (int) $enabled, 'id' => $userId]);
        if (!$enabled) {
            $this->pdo->prepare(
                "UPDATE booking_notifications SET status = 'cancelled', claimed_at = NULL
                 WHERE recipient_id = :id AND status IN ('pending', 'sending')"
            )->execute(['id' => $userId]);
        }
    }

    private function setPushNotifications(int $userId, bool $enabled): void
    {
        $this->pdo->prepare(
            'INSERT INTO push_preferences (user_id, enabled) VALUES (:id, :enabled)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)'
        )->execute(['id' => $userId, 'enabled' => (int) $enabled]);
        if (!$enabled) {
            $this->pdo->prepare(
                'DELETE d FROM push_deliveries d JOIN push_subscriptions s ON s.id = d.subscription_id
                 WHERE s.user_id = :id'
            )->execute(['id' => $userId]);
        }
    }

    public function setPassword(int $id, string $password, string $passwordConfirmation): void
    {
        $this->updatePassword($id, $password, $passwordConfirmation, null);
    }

    public function changeOwnPassword(int $id, string $currentPassword, string $password, string $passwordConfirmation): void
    {
        $this->updatePassword($id, $password, $passwordConfirmation, $currentPassword);
    }

    private function updatePassword(int $id, string $password, string $passwordConfirmation, ?string $currentPassword): void
    {
        AuthService::validatePassword($password);
        if (!hash_equals($password, $passwordConfirmation)) {
            throw new RuntimeException('Die Passwörter stimmen nicht überein.');
        }

        $this->pdo->beginTransaction();
        try {
            $target = $this->pdo->prepare('SELECT password_hash, status FROM users WHERE id = :id FOR UPDATE');
            $target->execute(['id' => $id]);
            $user = $target->fetch();
            if ($user === false) {
                throw new RuntimeException('Der Benutzer wurde nicht gefunden.');
            }
            if ($currentPassword !== null && ($user['status'] !== 'active'
                || !is_string($user['password_hash']) || !password_verify($currentPassword, $user['password_hash']))) {
                throw new RuntimeException('Das aktuelle Passwort ist nicht korrekt.');
            }

            $this->pdo->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id')
                ->execute([
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'id' => $id,
                ]);
            $this->pdo->prepare('DELETE FROM password_resets WHERE user_id = :user_id')
                ->execute(['user_id' => $id]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function deactivate(int $id, int $actorId): void
    {
        if ($id === $actorId) {
            throw new RuntimeException('Du kannst dein eigenes Benutzerkonto nicht deaktivieren.');
        }

        $this->pdo->beginTransaction();
        try {
            $target = $this->pdo->prepare('SELECT id, role, status FROM users WHERE id = :id FOR UPDATE');
            $target->execute(['id' => $id]);
            $user = $target->fetch();
            if ($user === false || $user['status'] === 'inactive') {
                throw new RuntimeException('Das Konto wurde nicht gefunden oder ist bereits deaktiviert.');
            }

            if ($user['role'] === 'admin') {
                $admins = $this->pdo->query(
                    "SELECT id FROM users WHERE role = 'admin' AND status = 'active' FOR UPDATE"
                )->fetchAll();
                $adminCount = count($admins);
                if ($user['status'] === 'active' && $adminCount <= 1) {
                    throw new RuntimeException('Der letzte aktive Administrator kann nicht deaktiviert werden.');
                }
            }

            $this->pdo->prepare(
                "UPDATE users SET status = 'inactive', invite_token_hash = NULL, invite_expires_at = NULL
                 WHERE id = :id"
            )->execute(['id' => $id]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function delete(int $id, int $actorId): void
    {
        if ($id === $actorId) {
            throw new RuntimeException('Du kannst dein eigenes Benutzerkonto nicht löschen.');
        }

        $this->pdo->beginTransaction();
        try {
            $target = $this->pdo->prepare('SELECT id, role, status FROM users WHERE id = :id FOR UPDATE');
            $target->execute(['id' => $id]);
            $user = $target->fetch();
            if ($user === false) {
                throw new RuntimeException('Der Benutzer wurde nicht gefunden.');
            }

            if ($user['role'] === 'admin' && $user['status'] === 'active') {
                $admins = $this->pdo->query(
                    "SELECT id FROM users WHERE role = 'admin' AND status = 'active' FOR UPDATE"
                )->fetchAll();
                if (count($admins) <= 1) {
                    throw new RuntimeException('Der letzte aktive Administrator kann nicht gelöscht werden.');
                }
            }

            $this->pdo->prepare(
                'UPDATE booking_groups
                 SET created_by = CASE WHEN created_by = :created_by_set THEN NULL ELSE created_by END,
                     requested_by = CASE WHEN requested_by = :requested_by_set THEN NULL ELSE requested_by END
                 WHERE created_by = :created_by_match OR requested_by = :requested_by_match'
            )->execute([
                'created_by_set' => $id,
                'requested_by_set' => $id,
                'created_by_match' => $id,
                'requested_by_match' => $id,
            ]);
            $this->pdo->prepare('UPDATE booking_overrides SET actor_id = NULL WHERE actor_id = :actor_id')
                ->execute(['actor_id' => $id]);
            $this->pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $id]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function changeRole(int $id, string $role, int $actorId): void
    {
        if (!in_array($role, ['admin', 'manager', 'trainer'], true)) {
            throw new RuntimeException('Rolle ungültig.');
        }
        if ($id === $actorId && $role !== 'admin') {
            throw new RuntimeException('Du kannst deine eigene Administratorrolle nicht ändern.');
        }

        $this->pdo->beginTransaction();
        try {
            $target = $this->pdo->prepare('SELECT id, role, status FROM users WHERE id = :id FOR UPDATE');
            $target->execute(['id' => $id]);
            $user = $target->fetch();
            if ($user === false || $user['status'] === 'inactive') {
                throw new RuntimeException('Das Konto wurde nicht gefunden oder ist deaktiviert.');
            }

            if ($user['role'] === 'admin' && $user['status'] === 'active' && $role !== 'admin') {
                $admins = $this->pdo->query(
                    "SELECT id FROM users WHERE role = 'admin' AND status = 'active' FOR UPDATE"
                )->fetchAll();
                if (count($admins) <= 1) {
                    throw new RuntimeException('Die Rolle des letzten aktiven Administrators kann nicht geändert werden.');
                }
            }

            $this->pdo->prepare('UPDATE users SET role = :role WHERE id = :id')
                ->execute(['role' => $role, 'id' => $id]);
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
