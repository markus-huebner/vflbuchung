<?php
declare(strict_types=1);

use App\Config;
use App\EnvironmentFile;
use App\RuntimeConfiguration;
use App\SystemSettings;
use App\Views;

require dirname(__DIR__) . '/www/vendor/autoload.php';

$config = Config::fromEnvironment('/dev/null', '/dev/null');
$input = [];
foreach (EnvironmentFile::KEYS as $key) {
    $input[$key] = $config->has($key) ? $config->get($key) : '';
}
$input['MAIL_TRANSPORT'] = 'smtp-auth';
$input['MAIL_HOST'] = 'mail.example.test';
$input['MAIL_PORT'] = '587';
$input['MAIL_USERNAME'] = 'mailer';
$input['MAIL_PASSWORD'] = 'mail-secret';
$input['MAIL_ENCRYPTION'] = 'tls';
$config = $config->withOverrides($input);
$settingsPath = sys_get_temp_dir() . '/vfl-settings-' . bin2hex(random_bytes(8)) . '.env';
$settings = new SystemSettings($config, new RuntimeConfiguration($settingsPath));

try {
    $input['DB_PASSWORD'] = '';
    $input['MAIL_PASSWORD'] = '';
    $view = Views::systemSettings($config, ['pending' => ['update.php']], 'csrf-test');
    if (str_contains($view, $config->get('DB_PASSWORD')) || str_contains($view, 'mail-secret')
        || !str_contains($view, 'action=system-settings-save')
        || !str_contains($view, 'api=system-settings-database-test')
        || !str_contains($view, 'api=system-settings-database-save')
        || !str_contains($view, 'api=system-settings-mail-test')
        || !str_contains($view, 'api=system-settings-mail-save')
        || !str_contains($view, 'action=database-migrate')
        || !str_contains($view, 'update.php')) {
        throw new RuntimeException('Settings dialogs and migration forms must not expose passwords.');
    }
    $legacyView = Views::systemSettings($config->withOverrides(['APP_ENV' => 'local']), [], 'csrf-test');
    if (!str_contains($legacyView, '<option value="debug" selected>debug</option>')
        || str_contains($legacyView, '<option value="local"')) {
        throw new RuntimeException('Legacy settings must show debug as the selected environment.');
    }

    $returned = $settings->save('database', $input);
    if (isset($returned['DB_PASSWORD']) || isset($returned['MAIL_PASSWORD'])) {
        throw new RuntimeException('Save results must not expose passwords.');
    }
    $saved = EnvironmentFile::read($settingsPath);
    if ($saved['DB_PASSWORD'] !== $config->get('DB_PASSWORD') || $saved['MAIL_PASSWORD'] !== 'mail-secret') {
        throw new RuntimeException('Blank password fields must retain existing credentials.');
    }
    $settings->testDatabase($input);
    if (EnvironmentFile::read($settingsPath) !== $saved) {
        throw new RuntimeException('Testing a database connection must not save settings.');
    }
    foreach ([
        ['application', ['APP_URL' => 'not-a-url']],
        ['mail', ['MAIL_FROM' => 'not-an-email']],
        ['database', ['DB_PORT' => '0']],
        ['mail', ['MAIL_USERNAME' => 'another-user']],
        ['database', ['DB_HOST' => ['invalid']]],
        ['database', ['DB_PORT' => '1']],
    ] as [$group, $invalid]) {
        try {
            $settings->save($group, array_replace($input, $invalid));
            throw new LogicException('Invalid settings were accepted.');
        } catch (RuntimeException $exception) {
            if (EnvironmentFile::read($settingsPath) !== $saved) {
                throw new LogicException('Invalid settings must not be persisted.', 0, $exception);
            }
        }
    }
    $updated = $settings->valuesFromInput('mail', array_replace($input, ['MAIL_PASSWORD' => 'new-mail-secret']));
    if ($updated['MAIL_PASSWORD'] !== 'new-mail-secret') {
        throw new RuntimeException('A new password must replace the stored password.');
    }
    try {
        $settings->testMail($input, 'not-an-email');
        throw new LogicException('Invalid test email recipient was accepted.');
    } catch (RuntimeException $exception) {
        if (EnvironmentFile::read($settingsPath) !== $saved) {
            throw new LogicException('A mail test must not save settings.', 0, $exception);
        }
    }
    if (getenv('SYSTEM_SETTINGS_TEST_MAIL') === '1') {
        $testMail = array_replace($input, [
            'MAIL_HOST' => 'mailpit', 'MAIL_PORT' => '1025', 'MAIL_USERNAME' => 'mailpit',
            'MAIL_PASSWORD' => 'mailpit-local-password', 'MAIL_ENCRYPTION' => 'none',
        ]);
        $settings->testMail($testMail, 'system-settings-test@example.test');
        if (EnvironmentFile::read($settingsPath) !== $saved) {
            throw new RuntimeException('Sending a test email must not save settings.');
        }
    }

    $settings->save('mail', array_replace($input, ['MAIL_FROM_NAME' => 'Neuer Absender']));
    $mailSaved = EnvironmentFile::read($settingsPath);
    if ($mailSaved['MAIL_FROM_NAME'] !== 'Neuer Absender' || $mailSaved['DB_NAME'] !== $saved['DB_NAME']) {
        throw new RuntimeException('Saving mail settings must preserve database settings.');
    }
    $reloaded = Config::fromEnvironment($settingsPath, $settingsPath);
    $settings = new SystemSettings($reloaded, new RuntimeConfiguration($settingsPath));
    $settings->save('application', ['APP_ENV' => $input['APP_ENV'], 'APP_URL' => 'https://updated.example.test']);
    $applicationSaved = EnvironmentFile::read($settingsPath);
    if ($applicationSaved['APP_URL'] !== 'https://updated.example.test'
        || $applicationSaved['MAIL_FROM_NAME'] !== 'Neuer Absender') {
        throw new RuntimeException('Saving application settings must preserve mail settings.');
    }
    $settings->save('application', ['APP_ENV' => 'local', 'APP_URL' => 'https://updated.example.test']);
    if (EnvironmentFile::read($settingsPath)['APP_ENV'] !== 'debug') {
        throw new RuntimeException('Saving legacy local settings must persist the renamed debug value.');
    }
    echo "System settings checks passed.\n";
} finally {
    if (is_file($settingsPath)) {
        unlink($settingsPath);
    }
}
