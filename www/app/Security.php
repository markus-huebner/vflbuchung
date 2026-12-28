<?php
declare(strict_types=1);

namespace App;

use RuntimeException;

final class Security
{
    private const REMEMBER_SECONDS = 30 * 86400;
    private const IDLE_SECONDS = 1440;

    public static function startSession(): void
    {
        self::useSessionDirectory(dirname(__DIR__) . '/storage/sessions');
        ini_set('session.gc_maxlifetime', (string) self::REMEMBER_SECONDS);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('verein_session');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        // Session files live as long as remembered logins, so other logins need their own idle timeout.
        $maxIdle = empty($_SESSION['remember']) ? self::IDLE_SECONDS : self::REMEMBER_SECONDS;
        if (isset($_SESSION['user_id'], $_SESSION['last_seen']) && time() - (int) $_SESSION['last_seen'] > $maxIdle) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['last_seen'] = time();

        if (!isset($_SESSION['created_at'])) {
            session_regenerate_id(true);
            $_SESSION['created_at'] = time();
        } elseif (time() - (int) $_SESSION['created_at'] > 1800) {
            session_regenerate_id(true);
            $_SESSION['created_at'] = time();
        }
        self::persistSessionCookie();
    }

    /** Must follow every session ID change, which would otherwise send a browser-session cookie. */
    public static function persistSessionCookie(): void
    {
        if (empty($_SESSION['remember']) || headers_sent()) {
            return;
        }
        $params = session_get_cookie_params();
        setcookie(session_name(), session_id(), [
            'expires' => time() + self::REMEMBER_SECONDS,
            'path' => $params['path'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'],
        ]);
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return (string) $_SESSION['csrf_token'];
    }

    public static function rotateCsrfToken(): void
    {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    public static function verifyCsrf(?string $token): void
    {
        if ($token === null || !hash_equals(self::csrfToken(), $token)) {
            throw new RuntimeException('Die Sitzung ist abgelaufen. Bitte lade die Seite neu.');
        }
    }

    public static function escape(?string $value): string
    {
        return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function useSessionDirectory(string $directory): void
    {
        // PHP's default directory is lost on updates and may be cleaned up much earlier.
        if ((is_dir($directory) || @mkdir($directory, 0700)) && is_writable($directory)) {
            session_save_path($directory);
            return;
        }
        error_log('Session directory is not writable; remembered logins may expire early.');
    }

    public static function randomToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }
}
