<?php
declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

final class AuthService
{
    private const SESSION_PASSWORD_HASH = '_auth_password_hash';
    private ?bool $loginActivityAvailable = null;

    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    private function findActiveUser(int $id): array|false
    {
        $statement = $this->pdo->prepare(
            "SELECT u.id, u.email, u.username, u.name, u.team_name, u.role, u.password_hash,
                    u.booking_notifications_enabled, COALESCE(p.enabled, 1) AS push_notifications_enabled,
                    (b.user_id IS NOT NULL) AS is_beta_user
             FROM users u LEFT JOIN push_preferences p ON p.user_id = u.id
             LEFT JOIN beta_users b ON b.user_id = u.id
             WHERE u.id = :id AND u.status = 'active'"
        );
        $statement->execute(['id' => $id]);

        return $statement->fetch();
    }

    public function currentUser(): ?array
    {
        $id = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null) {
            return null;
        }

        try {
            $user = $this->findActiveUser($id);
        } catch (\PDOException $exception) {
            if ($exception->getCode() !== '42S02') {
                throw $exception;
            }
            // Without these tables nobody, including admins, can reach the migration page.
            $setup = new DatabaseSetup($this->pdo);
            $setup->createPushTables();
            $setup->createBetaUsers();
            $user = $this->findActiveUser($id);
        }
        if ($user === false || !is_string($user['password_hash'])
            || !is_string($_SESSION[self::SESSION_PASSWORD_HASH] ?? null)
            || !hash_equals($user['password_hash'], $_SESSION[self::SESSION_PASSWORD_HASH])) {
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['created_at'] = time();
            Security::rotateCsrfToken();
            return null;
        }

        $teams = new TeamService($this->pdo);
        $user['teams'] = $teams->all(true);
        $user['assigned_teams'] = $teams->forUser((int) $user['id']);
        return $user;
    }

    public function authenticate(string $identifier, string $password, bool $remember = false): bool
    {
        $identifier = mb_strtolower(trim($identifier));
        if (str_contains($identifier, '@')) {
            $statement = $this->pdo->prepare(
                'SELECT id, password_hash, status FROM users WHERE email = :identifier LIMIT 1'
            );
        } else {
            $statement = $this->pdo->prepare(
                'SELECT id, password_hash, status FROM users WHERE username = :identifier LIMIT 1'
            );
        }
        $statement->execute(['identifier' => $identifier]);
        $user = $statement->fetch();

        $dummyHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $hash = is_array($user) && is_string($user['password_hash'])
            ? $user['password_hash']
            : $dummyHash;
        $validPassword = password_verify($password, $hash);

        if (!is_array($user) || $user['status'] !== 'active' || !$validPassword) {
            return false;
        }

        $this->recordSuccessfulLogin((int) $user['id']);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION[self::SESSION_PASSWORD_HASH] = (string) $user['password_hash'];
        $_SESSION['created_at'] = time();
        $_SESSION['remember'] = $remember;
        Security::rotateCsrfToken();
        Security::persistSessionCookie();

        return true;
    }

    public function createBookingAccessToken(int $userId, ?int $targetOccurrenceId = null): string
    {
        $token = Security::randomToken();
        $this->pdo->exec('DELETE FROM booking_access_tokens WHERE expires_at <= UTC_TIMESTAMP()');
        $statement = $this->pdo->prepare(
            "INSERT INTO booking_access_tokens (user_id, target_occurrence_id, token_hash, expires_at)
             SELECT id, :target_occurrence_id, :token_hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 DAY)
             FROM users WHERE id = :user_id AND status = 'active'"
        );
        $statement->execute([
            'user_id' => $userId,
            'target_occurrence_id' => $targetOccurrenceId,
            'token_hash' => Security::tokenHash($token),
        ]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Für das Empfängerkonto konnte kein Anmeldelink erstellt werden.');
        }

        return $token;
    }

    public function validateRegistrationAccessToken(string $token): void
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            throw new RuntimeException('Der Link ist ungültig oder abgelaufen.');
        }
        $statement = $this->pdo->prepare(
            "SELECT 1 FROM registration_access_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = :token_hash AND t.expires_at > UTC_TIMESTAMP()
               AND u.status = 'active' AND u.role = 'admin'"
        );
        $statement->execute(['token_hash' => Security::tokenHash($token)]);
        if ($statement->fetchColumn() === false) {
            throw new RuntimeException('Der Link ist ungültig oder abgelaufen.');
        }
    }

    public function authenticateBookingAccessToken(string $token): ?int
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            throw new RuntimeException('Der Anmeldelink ist ungültig oder abgelaufen.');
        }

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                "SELECT t.user_id, t.target_occurrence_id
                 FROM booking_access_tokens t
                 JOIN users u ON u.id = t.user_id
                 WHERE t.token_hash = :token_hash
                   AND t.expires_at > UTC_TIMESTAMP()
                   AND u.status = 'active'
                 LIMIT 1 FOR UPDATE"
            );
            $statement->execute(['token_hash' => Security::tokenHash($token)]);
            $access = $statement->fetch();
            if ($access === false) {
                throw new RuntimeException('Der Anmeldelink ist ungültig oder abgelaufen.');
            }

            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $this->loginAfterEmailVerification((int) $access['user_id']);

        return $access['target_occurrence_id'] === null
            ? null
            : (int) $access['target_occurrence_id'];
    }

    public function prepareEmailAction(string $page, string $token): void
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            throw new RuntimeException('Der Link ist ungültig oder abgelaufen.');
        }
        $sql = match ($page) {
            'invite' => "SELECT id FROM users
                         WHERE invite_token_hash = :token_hash AND status = 'invited'
                           AND invite_expires_at > UTC_TIMESTAMP()",
            'reset' => "SELECT r.user_id FROM password_resets r
                        JOIN users u ON u.id = r.user_id AND u.status = 'active'
                        WHERE r.token_hash = :token_hash AND r.expires_at > UTC_TIMESTAMP()",
        };
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['token_hash' => Security::tokenHash($token)]);
        if ($statement->fetchColumn() === false) {
            throw new RuntimeException('Der Link ist ungültig oder abgelaufen.');
        }
        if (isset($_SESSION['user_id'])) {
            $this->replaceEmailSession(null);
        }
    }

    public function loginAfterEmailVerification(int $userId): void
    {
        $statement = $this->pdo->prepare(
            "SELECT id, password_hash FROM users WHERE id = :id AND status = 'active'"
        );
        $statement->execute(['id' => $userId]);
        $user = $statement->fetch();
        if ($user === false || !is_string($user['password_hash'])) {
            throw new RuntimeException('Das Empfängerkonto ist nicht mehr aktiv.');
        }
        $this->recordSuccessfulLogin($userId);
        $this->replaceEmailSession($userId, $user['password_hash']);
    }

    private function recordSuccessfulLogin(int $userId): void
    {
        $this->loginActivityAvailable ??= (new DatabaseSetup($this->pdo))->hasTable('user_login_events');
        if (!$this->loginActivityAvailable) {
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = :id'
            )->execute(['id' => $userId]);
            $this->pdo->prepare(
                'INSERT INTO user_login_events (user_id, logged_at) VALUES (:user_id, UTC_TIMESTAMP())'
            )->execute(['user_id' => $userId]);
            (new DatabaseSetup($this->pdo))->purgeExpiredUserLoginEvents();
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function replaceEmailSession(?int $userId, ?string $passwordHash = null): void
    {
        // A link for the already remembered account must not end its persistent login.
        $remember = $userId !== null && !empty($_SESSION['remember'])
            && (int) ($_SESSION['user_id'] ?? 0) === $userId;
        $_SESSION = [];
        session_regenerate_id(true);
        if ($remember) {
            $_SESSION['remember'] = true;
        }
        if ($userId !== null) {
            $_SESSION['user_id'] = $userId;
            $_SESSION[self::SESSION_PASSWORD_HASH] = $passwordHash;
        }
        $_SESSION['created_at'] = time();
        Security::rotateCsrfToken();
        Security::persistSessionCookie();
    }

    public function refreshPasswordSession(int $userId): void
    {
        if (filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT) !== $userId) {
            throw new RuntimeException('Die Anmeldung konnte nach der Passwortänderung nicht aktualisiert werden.');
        }

        $statement = $this->pdo->prepare(
            "SELECT password_hash FROM users WHERE id = :id AND status = 'active'"
        );
        $statement->execute(['id' => $userId]);
        $passwordHash = $statement->fetchColumn();
        if (!is_string($passwordHash)) {
            throw new RuntimeException('Das Benutzerkonto konnte nach der Passwortänderung nicht geladen werden.');
        }

        session_regenerate_id(true);
        $_SESSION[self::SESSION_PASSWORD_HASH] = $passwordHash;
        $_SESSION['created_at'] = time();
        Security::rotateCsrfToken();
        Security::persistSessionCookie();
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        session_destroy();
    }

    public function createInitialAdmin(
        string $email,
        string $username,
        string $name,
        string $password,
        string $teamName = ''
    ): void {
        $this->validatePassword($password);
        $email = self::normalizeOptionalEmail($email);
        $username = self::normalizeUsername($username);
        $name = self::validateName($name);
        $teamName = self::validateOptionalTeamName($teamName);
        $this->pdo->beginTransaction();
        try {
            $setting = $this->pdo->query(
                "SELECT setting_value FROM app_settings WHERE setting_key = 'initial_admin_created' FOR UPDATE"
            )->fetchColumn();
            $adminCount = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM users WHERE role = 'admin'"
            )->fetchColumn();

            if ($setting !== '0' || $adminCount > 0) {
                throw new RuntimeException('Der erste Administrator wurde bereits eingerichtet.');
            }

            $statement = $this->pdo->prepare(
                "INSERT INTO users (email, username, name, team_name, password_hash, role, status, is_initial_admin)
                 VALUES (:email, :username, :name, :team_name, :password_hash, 'admin', 'active', 1)"
            );
            $statement->execute([
                'email' => $email,
                'username' => $username,
                'name' => $name,
                'team_name' => $teamName,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
            if ($teamName !== null) {
                $userId = (int) $this->pdo->lastInsertId();
                $this->pdo->prepare('INSERT INTO teams (name) VALUES (?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)')->execute([$teamName]);
                (new TeamService($this->pdo))->setUserTeams($userId, [(int) $this->pdo->lastInsertId()]);
            }
            $this->pdo->prepare(
                "UPDATE app_settings SET setting_value = '1' WHERE setting_key = 'initial_admin_created'"
            )->execute();
            $this->pdo->commit();
        } catch (\PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception->getCode() === '23000') {
                throw new RuntimeException('Diese E-Mail-Adresse oder dieser Benutzername ist bereits vergeben.', 0, $exception);
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function loginAfterSetup(string $username): void
    {
        $statement = $this->pdo->prepare(
            "SELECT id, password_hash FROM users
             WHERE username = :username AND role = 'admin' AND status = 'active'"
        );
        $statement->execute(['username' => self::normalizeUsername($username)]);
        $user = $statement->fetch();
        if ($user === false || !is_string($user['password_hash'])) {
            throw new RuntimeException('Das Administratorkonto konnte nicht geladen werden.');
        }

        $this->recordSuccessfulLogin((int) $user['id']);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION[self::SESSION_PASSWORD_HASH] = $user['password_hash'];
        $_SESSION['created_at'] = time();
        Security::rotateCsrfToken();
    }

    public static function normalizeEmail(string $email): string
    {
        $normalized = mb_strtolower(trim($email));
        if (!filter_var($normalized, FILTER_VALIDATE_EMAIL) || strlen($normalized) > 254) {
            throw new RuntimeException('Bitte gib eine gültige E-Mail-Adresse an.');
        }

        return $normalized;
    }

    public static function normalizeOptionalEmail(string $email): ?string
    {
        return trim($email) === '' ? null : self::normalizeEmail($email);
    }

    public static function validateName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 241) {
            throw new RuntimeException('Der Name muss zwischen 1 und 241 Zeichen lang sein.');
        }

        return $name;
    }

    public static function validateOptionalTeamName(string $teamName): ?string
    {
        $teamName = trim($teamName);
        if ($teamName === '') {
            return null;
        }
        if (mb_strlen($teamName) > 120) {
            throw new RuntimeException('Die Mannschaft darf höchstens 120 Zeichen lang sein.');
        }

        return $teamName;
    }

    public static function normalizeUsername(string $username): string
    {
        $username = mb_strtolower(trim($username));
        if (!preg_match('/\A[a-z0-9][a-z0-9._-]{2,79}\z/', $username)) {
            throw new RuntimeException('Der Benutzername muss 3 bis 80 Zeichen lang sein und darf nur Buchstaben, Zahlen, Punkt, Bindestrich und Unterstrich enthalten.');
        }

        return $username;
    }

    public static function validatePassword(string $password): void
    {
        if (strlen($password) < 12 || strlen($password) > 200) {
            throw new RuntimeException('Das Passwort muss zwischen 12 und 200 Zeichen lang sein.');
        }
    }
}
