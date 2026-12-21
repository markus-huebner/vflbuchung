<?php
declare(strict_types=1);

namespace App;

use RuntimeException;

final class Config
{
    private array $values;

    private function __construct(array $values, private readonly bool $environmentFileExists)
    {
        if (($values['APP_ENV'] ?? null) === 'local') {
            $values['APP_ENV'] = 'debug';
        }
        $this->values = $values;
    }

    public static function fromEnvironment(
        ?string $runtimeConfigPath = null,
        ?string $environmentFilePath = null
    ): self
    {
        $hostConfigPath = dirname(__DIR__) . '/config/hosting.php';
        $hostValues = [];
        if (is_file($hostConfigPath)) {
            $hostValues = require $hostConfigPath;
            if (!is_array($hostValues)) {
                throw new RuntimeException('Die Hosting-Konfiguration ist ungültig.');
            }
            foreach ($hostValues as $key => $value) {
                if ($key === 'APP_SETUP_TOKEN') {
                    continue;
                }
                if (!in_array($key, EnvironmentFile::KEYS, true) || !is_string($value)) {
                    throw new RuntimeException('Die Hosting-Konfiguration enthält ungültige Werte.');
                }
            }
        }

        $environmentPath = $environmentFilePath ?? self::environmentFilePath();
        $environmentFileValues = EnvironmentFile::read($environmentPath);
        $values = [];
        $runtimeValues = (new RuntimeConfiguration($runtimeConfigPath))->load();
        foreach (EnvironmentFile::KEYS as $key) {
            $value = getenv($key);
            $configuredValue = $runtimeValues[$key]
                ?? ($value === false
                    ? ($environmentFileValues[$key] ?? ($hostValues[$key] ?? null))
                    : $value);
            if ($configuredValue !== null) {
                $values[$key] = $configuredValue;
            }
        }

        return new self($values, is_file($environmentPath));
    }

    public static function environmentFilePath(): string
    {
        return dirname(__DIR__) . '/config/.env';
    }

    public function withOverrides(array $overrides): self
    {
        $values = $this->values;
        foreach ($overrides as $key => $value) {
            if (!in_array($key, EnvironmentFile::KEYS, true) || !is_string($value)) {
                throw new RuntimeException('Die Anwendungskonfiguration enthält ungültige Werte.');
            }
            $values[$key] = $value;
        }

        return new self($values, $this->environmentFileExists);
    }

    public function isSetupRequired(): bool
    {
        foreach (EnvironmentFile::KEYS as $key) {
            if (!in_array($key, EnvironmentFile::OPTIONAL_KEYS, true) && !$this->has($key)) {
                return true;
            }
        }
        if ($this->has('MAIL_REPLY_TO') && $this->get('MAIL_REPLY_TO') !== ''
            && (strlen($this->get('MAIL_REPLY_TO')) > 254
                || !filter_var($this->get('MAIL_REPLY_TO'), FILTER_VALIDATE_EMAIL))) {
            return true;
        }
        $mailTransport = !$this->has('MAIL_TRANSPORT') || $this->get('MAIL_TRANSPORT') === ''
            ? 'mail'
            : $this->get('MAIL_TRANSPORT');
        if (!in_array($mailTransport, ['mail', 'smtp', 'smtp-auth'], true)) {
            return true;
        }
        if (in_array($mailTransport, ['smtp', 'smtp-auth'], true)) {
            $smtpHost = $this->values['MAIL_HOST'] ?? '';
            $smtpPort = filter_var($this->values['MAIL_PORT'] ?? '', FILTER_VALIDATE_INT);
            $smtpEncryption = $this->values['MAIL_ENCRYPTION'] ?? '';
            $smtpUsername = $this->values['MAIL_USERNAME'] ?? '';
            $smtpPassword = $this->values['MAIL_PASSWORD'] ?? '';
            $validSmtpHost = preg_match('/\A[A-Za-z0-9][A-Za-z0-9.-]*\z/', $smtpHost)
                || (str_starts_with($smtpHost, '[') && str_ends_with($smtpHost, ']')
                    && filter_var(substr($smtpHost, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false);
            if ($smtpHost === '' || strlen($smtpHost) > 255
                || !$validSmtpHost
                || $smtpPort === false || $smtpPort < 1 || $smtpPort > 65535
                || !in_array($smtpEncryption, ['none', 'tls', 'ssl'], true)
                || (($smtpUsername === '') !== ($smtpPassword === ''))
                || ($mailTransport === 'smtp-auth' && $smtpUsername === '')
                || strlen($smtpUsername) > 255 || strlen($smtpPassword) > 1024
                || preg_match('/[\x00-\x1F\x7F]/', $smtpUsername)
                || str_contains($smtpPassword, "\0")
                || preg_match('/[\r\n]/', $smtpPassword)) {
                return true;
            }
        }
        foreach (['APP_ENV', 'APP_URL', 'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'MAIL_FROM', 'MAIL_FROM_NAME'] as $key) {
            if (trim($this->get($key)) === '') {
                return true;
            }
        }
        if (!in_array($this->get('APP_ENV'), ['debug', 'production'], true)) {
            return true;
        }
        $port = filter_var($this->get('DB_PORT'), FILTER_VALIDATE_INT);
        if ($port === false || $port < 1 || $port > 65535) {
            return true;
        }

        return $this->get('APP_ENV') === 'production' && !$this->environmentFileExists;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function get(string $key): string
    {
        if (!$this->has($key)) {
            throw new RuntimeException('Der Konfigurationswert ' . $key . ' fehlt.');
        }
        return $this->values[$key];
    }

    public function isDebug(): bool
    {
        return $this->has('APP_ENV') && $this->get('APP_ENV') === 'debug';
    }
}
