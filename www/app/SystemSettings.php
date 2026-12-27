<?php
declare(strict_types=1);

namespace App;

use RuntimeException;

final class SystemSettings
{
    private const GROUPS = [
        'application' => ['APP_ENV', 'APP_URL'],
        'database' => ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'],
        'mail' => ['MAIL_TRANSPORT', 'MAIL_HOST', 'MAIL_PORT', 'MAIL_USERNAME', 'MAIL_PASSWORD',
            'MAIL_ENCRYPTION', 'MAIL_FROM', 'MAIL_FROM_NAME', 'MAIL_REPLY_TO'],
    ];

    public function __construct(
        private readonly Config $config,
        private readonly ?RuntimeConfiguration $storage = null
    ) {
    }

    public function valuesFromInput(string $group, array $input): array
    {
        if (!isset(self::GROUPS[$group])) {
            throw new RuntimeException('Die Auswahl der Systemeinstellungen ist ungültig.');
        }
        $values = [];
        foreach (EnvironmentFile::KEYS as $key) {
            if (in_array($key, ['WEB_PUSH_PUBLIC_KEY', 'WEB_PUSH_PRIVATE_KEY', 'WEB_PUSH_SUBJECT'], true)) {
                continue;
            }
            $value = in_array($key, self::GROUPS[$group], true)
                ? ($input[$key] ?? '')
                : ($this->config->has($key) ? $this->config->get($key) : '');
            if (!is_string($value)) {
                throw new RuntimeException('Die Systemeinstellungen enthalten ungültige Werte.');
            }
            $values[$key] = in_array($key, ['DB_PASSWORD', 'MAIL_PASSWORD'], true) ? $value : trim($value);
        }
        if ($values['MAIL_TRANSPORT'] === '' && $group !== 'mail') {
            $values['MAIL_TRANSPORT'] = 'mail';
        }

        foreach (['DB' => 'DB_USER', 'MAIL' => 'MAIL_USERNAME'] as $prefix => $userKey) {
            $passwordKey = $prefix . '_PASSWORD';
            $currentUser = $this->config->has($userKey) ? $this->config->get($userKey) : '';
            if ($values[$passwordKey] === '' && $values[$userKey] === $currentUser
                && $this->config->has($passwordKey)) {
                $values[$passwordKey] = $this->config->get($passwordKey);
            }
        }

        $wizard = new SetupWizard($this->config);
        $validated = $group === 'database'
            ? $wizard->validateDatabaseValues($values)
            : $wizard->validateApplicationValues($values);
        return array_replace($values, array_intersect_key($validated, array_flip(self::GROUPS[$group])));
    }

    public function testDatabase(array $input): void
    {
        (new SetupWizard($this->config))->testConnection($this->valuesFromInput('database', $input));
    }

    public function testMail(array $input, string $recipient): void
    {
        (new SetupWizard($this->config))->testMailDelivery($this->valuesFromInput('mail', $input), $recipient, false);
    }

    public function save(string $group, array $input): array
    {
        $values = $this->valuesFromInput($group, $input);
        if ($group === 'database') {
            (new SetupWizard($this->config))->testConnection($values);
        }
        ($this->storage ?? new RuntimeConfiguration())->save($values);
        return array_diff_key(
            array_intersect_key($values, array_flip(self::GROUPS[$group])),
            array_flip(['DB_PASSWORD', 'MAIL_PASSWORD'])
        );
    }
}
