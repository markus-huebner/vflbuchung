<?php
declare(strict_types=1);

use App\Config;
use App\SetupWizard;
use App\Mailer;
use App\Security;

require dirname(__DIR__) . '/www/vendor/autoload.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$scenario = $argv[1] ?? '';
$directory = (string) getenv('VFL_MAIL_TEST_DIRECTORY');
if ($scenario === '--smtp-server') {
    $readyPath = $argv[2] ?? '';
    $resultPath = $argv[3] ?? '';
    $rejectAuthentication = ($argv[4] ?? '') === 'reject-auth';
    $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    expect(is_resource($server), 'Could not start the local SMTP test server: ' . $errorMessage);
    $address = stream_socket_get_name($server, false);
    expect(is_string($address) && str_contains($address, ':'), 'Could not read the local SMTP test server address.');
    file_put_contents($readyPath, substr($address, strrpos($address, ':') + 1));
    $client = stream_socket_accept($server, 15);
    expect(is_resource($client), 'The SMTP client did not connect.');
    stream_set_timeout($client, 10);
    $username = '';
    $password = '';
    $message = '';
    $inData = false;
    fwrite($client, "220 localhost ESMTP test server\r\n");
    while (($line = fgets($client)) !== false) {
        $command = trim($line);
        if ($inData) {
            if ($command === '.') {
                $inData = false;
                fwrite($client, "250 2.0.0 queued\r\n");
            } else {
                $message .= $line;
            }
            continue;
        }
        if (str_starts_with($command, 'EHLO ') || str_starts_with($command, 'HELO ')) {
            fwrite($client, "250-localhost\r\n250-AUTH LOGIN PLAIN\r\n250 AUTH=LOGIN PLAIN\r\n");
        } elseif ($command === 'AUTH LOGIN') {
            fwrite($client, "334 VXNlcm5hbWU6\r\n");
            $username = base64_decode(trim((string) fgets($client)), true) ?: '';
            fwrite($client, "334 UGFzc3dvcmQ6\r\n");
            $password = base64_decode(trim((string) fgets($client)), true) ?: '';
            fwrite($client, $rejectAuthentication ? "535 5.7.8 Authentication credentials invalid\r\n" : "235 2.7.0 authenticated\r\n");
        } elseif (str_starts_with($command, 'AUTH PLAIN ')) {
            $credentials = base64_decode(substr($command, strlen('AUTH PLAIN ')), true);
            $parts = explode("\0", $credentials === false ? '' : $credentials);
            $username = $parts[1] ?? '';
            $password = $parts[2] ?? '';
            fwrite($client, $rejectAuthentication ? "535 5.7.8 Authentication credentials invalid\r\n" : "235 2.7.0 authenticated\r\n");
        } elseif ($command === 'AUTH PLAIN') {
            fwrite($client, "334\r\n");
            $credentials = base64_decode(trim((string) fgets($client)), true);
            $parts = explode("\0", $credentials === false ? '' : $credentials);
            $username = $parts[1] ?? '';
            $password = $parts[2] ?? '';
            fwrite($client, $rejectAuthentication ? "535 5.7.8 Authentication credentials invalid\r\n" : "235 2.7.0 authenticated\r\n");
        } elseif (str_starts_with($command, 'MAIL FROM:') || str_starts_with($command, 'RCPT TO:')) {
            fwrite($client, "250 2.1.0 accepted\r\n");
        } elseif ($command === 'DATA') {
            $inData = true;
            fwrite($client, "354 end with <CRLF>.<CRLF>\r\n");
        } elseif ($command === 'QUIT') {
            fwrite($client, "221 2.0.0 goodbye\r\n");
            break;
        } else {
            fwrite($client, "250 2.0.0 ok\r\n");
        }
    }
    file_put_contents($resultPath, json_encode([
        'username' => $username,
        'password' => $password,
        'message' => $message,
    ], JSON_THROW_ON_ERROR));
    fclose($client);
    fclose($server);
    exit;
}
if ($scenario === '--capture') {
    if (getenv('VFL_MAIL_TEST_FAIL') === '1') {
        exit(75);
    }
    expect(is_dir($directory), 'The isolated mail capture directory is missing.');
    $message = stream_get_contents(STDIN);
    expect($message !== false, 'Could not read the message handed to mail().');
    expect(
        file_put_contents($directory . '/' . bin2hex(random_bytes(8)) . '.eml', $message) !== false,
        'Could not capture the message.'
    );
    exit;
}

if ($scenario !== '') {
    $values = [
        'APP_ENV' => 'debug',
        'APP_URL' => 'https://setup.example.test',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '1',
        'DB_NAME' => 'setup_test',
        'DB_USER' => 'setup_user',
        'DB_PASSWORD' => 'setup-password',
        'MAIL_TRANSPORT' => 'mail',
        'MAIL_HOST' => '',
        'MAIL_PORT' => '',
        'MAIL_USERNAME' => '',
        'MAIL_PASSWORD' => '',
        'MAIL_ENCRYPTION' => '',
        'MAIL_FROM' => 'setup@example.test',
        'MAIL_FROM_NAME' => 'Setup Test',
        'MAIL_REPLY_TO' => 'antwort@example.test',
    ];
    if ($scenario === '--setup-success') {
        $values['MAIL_FROM_NAME'] = 'Setup <Club> & Test';
    }
    $config = Config::fromEnvironment()->withOverrides($values);
    if (in_array($scenario, ['--send-smtp', '--send-smtp-no-auth'], true)) {
        $authenticated = $scenario === '--send-smtp';
        $config = $config->withOverrides([
            'MAIL_TRANSPORT' => $authenticated ? 'smtp-auth' : 'smtp',
            'MAIL_HOST' => '127.0.0.1',
            'MAIL_PORT' => (string) file_get_contents($directory . '/smtp-port'),
            'MAIL_USERNAME' => $authenticated ? 'smtp-test-user' : '',
            'MAIL_PASSWORD' => $authenticated ? 'smtp-test-password' : '',
            'MAIL_ENCRYPTION' => 'none',
        ]);
        (new Mailer($config))->send(
            'recipient@example.test',
            'Authenticated SMTP test',
            '<p>SMTP HTML body</p>',
            'SMTP text body'
        );
        exit;
    }
    if ($scenario === '--send-success') {
        foreach (['', 'antwort@example.test'] as $replyTo) {
            (new Mailer($config->withOverrides(['MAIL_REPLY_TO' => $replyTo])))->send(
                'recipient@example.test',
                'Grüße vom VfL',
                '<p>Grüße als HTML</p>',
                'Grüße als Text'
            );
        }
        exit;
    }
    if ($scenario === '--setup-smtp-auth-failure') {
        Security::startSession();
        $_SESSION['_setup_database_verified'] = true;
        $_SESSION['_database_connection_setup'] = array_replace($values, [
            'APP_ENV' => 'debug',
            'APP_URL' => 'https://setup.example.test',
            'MAIL_TRANSPORT' => 'smtp-auth',
            'MAIL_HOST' => '127.0.0.1',
            'MAIL_PORT' => (string) file_get_contents($directory . '/smtp-port'),
            'MAIL_USERNAME' => 'smtp-test-user',
            'MAIL_PASSWORD' => 'stale-smtp-password',
            'MAIL_ENCRYPTION' => 'none',
        ]);
        $_POST = [
            'APP_ENV' => 'debug',
            'APP_URL' => 'https://setup.example.test',
            'MAIL_TRANSPORT' => 'smtp-auth',
            'MAIL_HOST' => '127.0.0.1',
            'MAIL_PORT' => (string) file_get_contents($directory . '/smtp-port'),
            'MAIL_USERNAME' => 'smtp-test-user',
            'MAIL_PASSWORD' => '',
            'MAIL_ENCRYPTION' => 'none',
            'MAIL_FROM' => 'setup@example.test',
            'MAIL_FROM_NAME' => 'Setup Test',
            'MAIL_REPLY_TO' => '',
            'MAIL_TEST_RECIPIENT' => 'test@example.test',
        ];
        try {
            (new ReflectionMethod(SetupWizard::class, 'verifyApplicationDetails'))->invoke(new SetupWizard($config));
            throw new LogicException('A rejected SMTP authentication must fail setup.');
        } catch (RuntimeException $exception) {
            expect(str_contains($exception->getMessage(), 'SMTP-Anmeldung wurde abgelehnt'),
                'SMTP authentication failure should identify rejected credentials.');
            expect($_SESSION['_database_connection_setup']['MAIL_PASSWORD'] === '',
                'A rejected SMTP password must be cleared so a retry requires re-entry.');
        } finally {
            session_destroy();
        }
        exit;
    }
    if (in_array($scenario, ['--send-failure', '--disabled-mail', '--invalid-recipient'], true)) {
        try {
            (new Mailer($config))->send(
                $scenario === '--invalid-recipient' ? "recipient@example.test\r\nBcc: other@example.test" : 'recipient@example.test',
                'Test',
                '<p>Test</p>',
                'Test'
            );
            throw new LogicException('A failed or invalid mail request must not be reported as successful.');
        } catch (RuntimeException $exception) {
            expect(
                str_contains($exception->getMessage(), $scenario === '--disabled-mail' ? 'nicht verfügbar' : 'nicht über PHP mail()'),
                'Mail errors must be reported explicitly.'
            );
        }
        exit;
    }

    Security::startSession();
    $_SESSION['_database_connection_setup'] = $values;
    $_SESSION['_setup_database_verified'] = true;
    $_SESSION['_database_connection_verified'] = true;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_GET = ['action' => 'database-connection-app'];
    $_POST = $values + [
        '_csrf' => Security::csrfToken(),
        'MAIL_TEST_RECIPIENT' => '  TEST@example.test  ',
    ];
    $path = Config::environmentFilePath();
    $before = is_file($path) ? file_get_contents($path) : null;
    register_shutdown_function(static function () use ($directory, $scenario, $path, $before): void {
        expect((is_file($path) ? file_get_contents($path) : null) === $before, 'Mail tests must not overwrite saved settings.');
        file_put_contents($directory . '/' . substr($scenario, 2) . '.json', json_encode($_SESSION, JSON_THROW_ON_ERROR));
        session_destroy();
    });
    if ($scenario === '--save-failure') {
        $_SESSION['_database_connection_mail_recipient'] = 'test@example.test';
        $_GET = ['action' => 'database-connection-save'];
    }
    if ($scenario === '--mail-before-database') {
        unset($_SESSION['_setup_database_verified']);
    }
    ob_start();
    (new SetupWizard($config))->run();
    $html = (string) ob_get_clean();
    if ($scenario === '--setup-success') {
        throw new LogicException('Successful mail setup must redirect to the database step.');
    }
    $error = match ($scenario) {
        '--save-failure' => 'Die Datenbankverbindung ist fehlgeschlagen',
        '--mail-before-database' => 'Bitte prüfe zuerst die Datenbankverbindung',
        default => 'nicht über PHP mail()',
    };
    expect(
        str_contains($html, $error),
        'Setup must report a failed mail handoff or database recheck.'
    );
    expect($_SESSION['_database_connection_setup'] === $values, 'Failed setup must retain all settings.');
    expect(!isset($_SESSION['_database_connection_verified']), 'Failed setup must invalidate the review.');
    if ($scenario === '--setup-failure') {
        expect($_SESSION['_setup_database_verified'] === true, 'A failed test mail must retain the completed database step.');
        expect(str_contains($html, 'name="MAIL_REPLY_TO" value="antwort@example.test"'), 'A failed test mail lost Reply-To.');
        expect(str_contains($html, 'name="MAIL_TEST_RECIPIENT" value="test@example.test"'), 'A failed test mail lost its recipient.');
    }
    exit;
}

expect(PHP_OS_FAMILY !== 'Windows', 'Run this test in the Linux webcontainer; it isolates PHP mail() through sendmail_path.');
$directory = sys_get_temp_dir() . '/vflbuchung-mail-' . bin2hex(random_bytes(8));
expect(mkdir($directory, 0700), 'Could not create the isolated mail test directory.');

try {
    $run = static function (string $scenario, bool $fail = false, bool $disabled = false) use ($directory): void {
        $command = [
            PHP_BINARY,
            '-d', 'sendmail_path=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --capture',
            '-d', 'session.save_path=' . $directory,
        ];
        if ($disabled) {
            array_push($command, '-d', 'disable_functions=mail');
        }
        array_push($command, __FILE__, $scenario);
        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, null, array_merge(getenv(), [
            'VFL_MAIL_TEST_DIRECTORY' => $directory,
            'VFL_MAIL_TEST_FAIL' => $fail ? '1' : '0',
        ]));
        expect(is_resource($process), 'Could not start the mail test scenario.');
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process) === 0, $scenario . ' failed: ' . $output . $errors);
    };

    $run('--send-success');
    $messages = glob($directory . '/*.eml');
    expect(count($messages) === 2, 'PHP mail() must hand off both messages.');
    $replyToCount = 0;
    foreach ($messages as $path) {
        $message = (string) file_get_contents($path);
        expect(str_contains($message, 'To: recipient@example.test'), 'The message has the wrong recipient.');
        expect(str_contains($message, 'From: Setup Test <setup@example.test>'), 'Reply-To must not change the sender.');
        expect(str_contains($message, 'multipart/alternative'), 'Messages must retain HTML and plain text alternatives.');
        $decoded = quoted_printable_decode($message);
        expect(str_contains($decoded, 'Grüße als HTML') && str_contains($decoded, 'Grüße als Text'), 'UTF-8 message bodies were lost.');
        expect(preg_match('/^Subject: (.+)$/m', $message, $subject) === 1, 'The message has no subject.');
        expect(iconv_mime_decode(trim($subject[1]), 0, 'UTF-8') === 'Grüße vom VfL', 'The UTF-8 subject was lost: ' . var_export($subject[1], true));
        if (str_contains($message, 'Reply-To:')) {
            expect(str_contains($message, 'Reply-To: antwort@example.test'), 'The Reply-To header is incorrect.');
            $replyToCount++;
        }
    }
    expect($replyToCount === 1, 'Only a nonempty Reply-To may add a reply header.');
    $runSmtpScenario = static function (
        string $scenario,
        string $username,
        string $password,
        bool $rejectAuthentication = false,
        bool $expectMessage = true
    ) use ($directory, $run): void {
        $readyPath = $directory . '/smtp-port';
        $resultPath = $directory . '/smtp-result.json';
        foreach ([$readyPath, $resultPath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $server = proc_open([
            PHP_BINARY,
            __FILE__,
            '--smtp-server',
            $readyPath,
            $resultPath,
            $rejectAuthentication ? 'reject-auth' : '',
        ], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $serverPipes, null, array_merge(getenv(), ['VFL_MAIL_TEST_DIRECTORY' => $directory]));
        expect(is_resource($server), 'Could not start the SMTP server scenario.');
        fclose($serverPipes[0]);
        $readyDeadline = microtime(true) + 5;
        while (!is_file($readyPath) && microtime(true) < $readyDeadline) {
            usleep(10000);
        }
        expect(is_file($readyPath), 'The SMTP test server did not become ready.');
        $run($scenario);
        $serverOutput = stream_get_contents($serverPipes[1]);
        $serverErrors = stream_get_contents($serverPipes[2]);
        fclose($serverPipes[1]);
        fclose($serverPipes[2]);
        expect(proc_close($server) === 0, 'SMTP test server failed: ' . $serverOutput . $serverErrors);
        $smtpResult = json_decode((string) file_get_contents($resultPath), true, 512, JSON_THROW_ON_ERROR);
        expect($smtpResult['username'] === $username && $smtpResult['password'] === $password,
            'SMTP authentication did not match the selected transport.');
        if ($expectMessage) {
            expect(str_contains($smtpResult['message'], 'To: recipient@example.test')
                && str_contains($smtpResult['message'], 'Authenticated SMTP test')
                && str_contains($smtpResult['message'], 'SMTP HTML body')
                && str_contains($smtpResult['message'], 'SMTP text body'),
                'SMTP did not hand off the expected message.');
        }
    };
    $runSmtpScenario('--send-smtp', 'smtp-test-user', 'smtp-test-password');
    $runSmtpScenario('--send-smtp-no-auth', '', '');
    $runSmtpScenario('--setup-smtp-auth-failure', 'smtp-test-user', 'stale-smtp-password', true, false);
    $run('--send-failure', true);
    $run('--disabled-mail', false, true);
    $run('--invalid-recipient');
    expect(count(glob($directory . '/*.eml')) === 2, 'Invalid or failed messages must not be delivered.');

    $run('--setup-success');
    $state = json_decode((string) file_get_contents($directory . '/setup-success.json'), true, 512, JSON_THROW_ON_ERROR);
    expect(($state['_database_connection_verified'] ?? false) === true, 'A successful handoff must authorize configuration review.');
    expect($state['_database_connection_mail_recipient'] === 'test@example.test', 'The test recipient must be normalized and retained in the session.');
    expect(!array_key_exists('MAIL_TEST_RECIPIENT', $state['_database_connection_setup']), 'The test recipient must not enter saved configuration.');
    expect(count(glob($directory . '/*.eml')) === 3, 'Setup must send exactly one test email.');
    $testMessage = (string) file_get_contents(array_values(array_diff(glob($directory . '/*.eml'), $messages))[0]);
    expect(str_contains($testMessage, 'To: test@example.test'), 'Setup must send to the separate test recipient, not the sender.');
    $decodedTestMessage = quoted_printable_decode($testMessage);
    expect(substr_count($decodedTestMessage, 'Platz- und Busbelegung - VfL Kaufering') >= 2
        && !str_contains($decodedTestMessage, 'Vereins-Buchungssystem'), 'The setup email must use the correct application name.');
    expect(preg_match('/<!doctype html>.*?<\/html>/s', $decodedTestMessage, $htmlPart) === 1, 'The test email must include a complete HTML layout.');
    $document = new DOMDocument();
    expect($document->loadHTML('<?xml encoding="UTF-8">' . $htmlPart[0]), 'The test email layout must be valid HTML.');
    $xpath = new DOMXPath($document);
    expect($xpath->evaluate('string(//img[@src="cid:vfl-fussball-logo"]/following-sibling::div[1])') === 'Platz- und Busbelegung',
        'The label below the logo must contain only the short application name.');
    expect(str_contains($htmlPart[0], 'Automatische Test-E-Mail von Platz- und Busbelegung - VfL Kaufering</td>'),
        'The setup email footer must retain the full application name.');
    expect(str_contains($xpath->evaluate('string(//h1)'), 'Deine Test-E-Mail ist da!')
        && $xpath->query('//h1//*[@aria-label="Einrichtung"]')->length === 1,
        'The test email must have a clear heading and setup icon.');
    expect($xpath->query('//table[@role="presentation" and @width="600"]')->length === 1, 'The test email must use the booking email card layout.');
    expect($xpath->query('//td[contains(@style, "background:#141210") and contains(@style, "border-bottom:3px solid #e1141b")]')->length === 1, 'The test email must use the football website header.');
    expect($xpath->query('//img[@src="cid:vfl-fussball-logo" and @alt="VfL Kaufering Fußball 1948" and @width="285"]')->length === 1, 'The test email must display the scaled football logo.');
    expect(preg_match('/Content-Type:\s*image\/png[^\r\n]*\r?\n(.*?\r?\n)\r?\n(.*?)(?=\r?\n--[^\r\n]+)/is', $testMessage, $image) === 1
        && str_contains($image[1], 'Content-ID: <vfl-fussball-logo>')
        && str_contains($image[1], 'Content-Disposition: inline')
        && base64_decode($image[2], true) === file_get_contents(dirname(__DIR__) . '/www/htdocs/assets/images/vfl-fussball-logo-email.png'),
        'The test email must embed the actual logo as an inline PNG.');
    expect($xpath->query('//a[contains(@style, "color:#e1141b") and contains(@style, "font-weight:bold")]')->length === 1, 'The test email must use the booking email link style.');
    expect(str_contains($htmlPart[0], 'Hallo,</p><div style="padding:16px;')
        && str_contains($htmlPart[0], '>diese Nachricht gehört')
        && str_contains(str_replace("\r\n", "\n", $decodedTestMessage), "Hallo,\n\ndiese Nachricht"),
        'The setup email must continue lowercase after the greeting in both formats.');
    expect($xpath->evaluate('string(//a[@href="https://setup.example.test/"])') === 'Zur Anwendung', 'The test email must link back to the configured application.');
    foreach (['Absender', 'Testempfänger', 'Antwortadresse', 'Versandart', 'antwort@example.test', 'PHP mail()'] as $detail) {
        expect(str_contains($document->textContent, $detail), 'The test email omitted ' . $detail);
    }
    expect(str_contains($htmlPart[0], 'Setup &lt;Club&gt; &amp; Test'), 'Mail settings must be escaped in the test email.');
    expect(str_contains(str_replace("\r\n", "\n", $decodedTestMessage), "Deine Mail-Einstellungen\nAbsender: Setup <Club> & Test"), 'The styled test email must retain its plain text alternative.');
    $run('--setup-failure', true);
    $run('--save-failure');
    $run('--mail-before-database');
    expect(count(glob($directory . '/*.eml')) === 3, 'Failed setup and save retries must not send additional messages.');
    echo "PHP mail setup test passed.\n";
} finally {
    foreach (glob($directory . '/*') as $path) {
        unlink($path);
    }
    rmdir($directory);
}
