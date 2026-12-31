<?php
declare(strict_types=1);

use App\Config;
use App\Database;

require getcwd() . '/www/vendor/autoload.php';

$config = Config::fromEnvironment('/dev/null', '/dev/null');
if (!preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME'))) {
    throw new RuntimeException('Run only with an isolated booking test database.');
}
$pdo = Database::connect($config);
$passwordHash = password_hash('TestBookingPassword123!', PASSWORD_DEFAULT);
foreach (['admin', 'trainer'] as $role) {
    $pdo->prepare(
        "INSERT INTO users (username, name, password_hash, role, status)
         VALUES (?, ?, ?, ?, 'active')"
    )->execute([$role, $role, $passwordHash, $role]);
    $actors[$role] = (int) $pdo->lastInsertId();
}
$pdo->exec("INSERT INTO resources (category_id, name) SELECT id, 'Testplatz' FROM resource_categories WHERE code = 'pitch'");
$resourceId = (int) $pdo->lastInsertId();
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($socket === false) {
    throw new RuntimeException('Cannot reserve test port: ' . $error);
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$process = proc_open([PHP_BINARY, '-S', $address, 'tests/booking-timing-router.php'], [
    0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a'],
], $pipes);
if (!is_resource($process)) {
    throw new RuntimeException('Cannot start test web server.');
}
fclose($pipes[0]);
try {
    $ready = false;
    for ($i = 0; $i < 100; $i++) {
        $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($connection !== false) {
            fclose($connection);
            $ready = true;
            break;
        }
        usleep(20000);
    }
    if (!$ready) {
        throw new RuntimeException('Test web server did not start.');
    }
    session_name('verein_session');
    App\Security::startSession();
    $_SESSION = [];
    session_write_close();
    foreach ($actors as $role => $actorId) {
        session_id(bin2hex(random_bytes(16)));
        session_start();
        $statement = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
        $statement->execute(['id' => $actorId]);
        $_SESSION = [
            'user_id' => $actorId,
            '_auth_password_hash' => $statement->fetchColumn(),
            'created_at' => time(),
            'csrf_token' => bin2hex(random_bytes(32)),
        ];
        $token = $_SESSION['csrf_token'];
        $sessionId = session_id();
        session_write_close();
        $overviewContext = stream_context_create(['http' => [
            'ignore_errors' => true, 'header' => "Cookie: verein_session=$sessionId\r\n",
        ]]);
        $overview = file_get_contents('http://' . $address . '/?page=booking-mails', false, $overviewContext);
        $expectedStatus = $role === 'admin' ? '200' : '403';
        if ($overview === false || !str_contains($http_response_header[0], $expectedStatus)
            || ($role === 'admin' && !str_contains($overview, 'Mailversand'))) {
            throw new RuntimeException('Only administrators and managers may access the booking-mail overview: '
                . ($http_response_header[0] ?? 'no status') . ' '
                . substr((string) $overview, 0, 400));
        }
        $body = http_build_query([
            '_csrf' => $token, 'event_type' => 'training', 'resource_mode' => 'pitch',
            'resource_ids' => [$resourceId], 'title' => 'Privater Testinhalt',
            'starts_at' => '2049-01-03T10:00', 'ends_at' => '2049-01-03T11:00',
            'frequency' => 'none',
        ]);
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'ignore_errors' => true,
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nCookie: verein_session=$sessionId\r\n",
            'content' => $body,
        ]]);
        $response = file_get_contents('http://' . $address . '/?api=booking-create', false, $context);
        if ($response === false || !str_contains($http_response_header[0], '200')) {
            throw new RuntimeException('Booking request failed: ' . ($response ?: 'no response'));
        }
        $result = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        if (($result['pending'] ?? null) !== ($role === 'trainer') || !isset($result['occurrence_id'])) {
            throw new RuntimeException('Unexpected booking response for ' . $role . ': ' . $response);
        }
        $headers = array_values(array_filter($http_response_header, static fn(string $line): bool => str_starts_with($line, 'Server-Timing: ')));
        if (count($headers) !== 1 || str_contains($headers[0], 'Privater')) {
            throw new RuntimeException('Missing or unsafe Server-Timing header.');
        }
        foreach (['startup', 'validation', 'storage', 'notifications', 'pagination'] as $phase) {
            if (!preg_match('/(?:^|, )' . $phase . ';dur=\d+\.\d{2}(?:,|$)/', substr($headers[0], strlen('Server-Timing: ')))) {
                throw new RuntimeException('Missing or invalid timing: ' . $phase);
            }
        }
        if ($role === 'admin') {
            $calendarContext = stream_context_create(['http' => [
                'header' => "Cookie: verein_session=$sessionId\r\n",
            ]]);
            $events = json_decode(file_get_contents(
                'http://' . $address . '/?api=events&type=pitch&start=2049-01-03&end=2049-01-04',
                false,
                $calendarContext
            ), true, 512, JSON_THROW_ON_ERROR);
            $event = array_values(array_filter($events, static fn(array $item): bool => $item['occurrence_id'] === $result['occurrence_id']))[0];
            if ($event['cancel_sends_mail'] !== false) {
                throw new RuntimeException('Direct bookings must not indicate a cancellation email.');
            }
            $body = http_build_query(['_csrf' => $token, 'assignment_id' => $event['assignment_id']]);
            $context = stream_context_create(['http' => [
                'method' => 'POST', 'ignore_errors' => true,
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nCookie: verein_session=$sessionId\r\n",
                'content' => $body, 'follow_location' => 0,
            ]]);
            file_get_contents('http://' . $address . '/?action=booking-cancel', false, $context);
            if (!str_contains($http_response_header[0], '303')) {
                throw new RuntimeException('Direct booking deletion did not redirect.');
            }
            $page = file_get_contents('http://' . $address . '/', false, $calendarContext);
            if ($page === false || str_contains($page, 'data-mail-feedback-success')) {
                throw new RuntimeException('Deleting a direct booking must not show a mail success dialog.');
            }

            $body = http_build_query([
                '_csrf' => $token, 'event_type' => 'training', 'resource_mode' => 'pitch',
                'resource_ids' => [$resourceId], 'title' => 'Angefragte Testbuchung',
                'starts_at' => '2049-01-03T10:00', 'ends_at' => '2049-01-03T11:00',
                'frequency' => 'none',
            ]);
            $context = stream_context_create(['http' => [
                'method' => 'POST', 'ignore_errors' => true,
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nCookie: verein_session=$sessionId\r\n",
                'content' => $body,
            ]]);
            $created = json_decode(file_get_contents('http://' . $address . '/?api=booking-create', false, $context), true, 512, JSON_THROW_ON_ERROR);
            $pdo->prepare('UPDATE users SET email = ? WHERE id = ?')->execute(['trainer@example.test', $actors['trainer']]);
            $pdo->prepare('UPDATE booking_groups g JOIN booking_occurrences o ON o.group_id = g.id SET g.requested_by = ? WHERE o.id = ?')
                ->execute([$actors['trainer'], $created['occurrence_id']]);
            $events = json_decode(file_get_contents(
                'http://' . $address . '/?api=events&type=pitch&start=2049-01-03&end=2049-01-04',
                false, $calendarContext
            ), true, 512, JSON_THROW_ON_ERROR);
            $event = array_values(array_filter($events, static fn(array $item): bool => $item['occurrence_id'] === $created['occurrence_id']))[0];
            if ($event['cancel_sends_mail'] !== true) {
                throw new RuntimeException('Requested bookings with a recipient must indicate a cancellation email.');
            }
            $context = stream_context_create(['http' => [
                'method' => 'POST', 'ignore_errors' => true,
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nCookie: verein_session=$sessionId\r\n",
                'content' => http_build_query(['_csrf' => $token, 'assignment_id' => $event['assignment_id']]),
                'follow_location' => 0,
            ]]);
            file_get_contents('http://' . $address . '/?action=booking-cancel', false, $context);
            if (!str_contains($http_response_header[0], '303')) {
                throw new RuntimeException('Requested booking deletion did not redirect.');
            }
            $page = file_get_contents('http://' . $address . '/', false, $calendarContext);
            if ($page === false || str_contains($page, 'data-mail-feedback-success')
                || !str_contains($page, 'Die Buchung wurde gelöscht.')) {
                throw new RuntimeException('Cancellation must show inline feedback without a mail dialog.');
            }
        }
        if ($role === 'trainer') {
            $assignment = $pdo->prepare('SELECT id FROM booking_resource_assignments WHERE occurrence_id = ?');
            $assignment->execute([$result['occurrence_id']]);
            $body = http_build_query(['_csrf' => $token, 'assignment_id' => $assignment->fetchColumn()]);
            $context = stream_context_create(['http' => [
                'method' => 'POST', 'ignore_errors' => true,
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nCookie: verein_session=$sessionId\r\n",
                'content' => $body, 'follow_location' => 0,
            ]]);
            file_get_contents('http://' . $address . '/?action=booking-delete', false, $context);
            if (!str_contains($http_response_header[0], '303')) {
                throw new RuntimeException('Request deletion did not redirect.');
            }
            $context = stream_context_create(['http' => [
                'header' => "Cookie: verein_session=$sessionId\r\n",
            ]]);
            $page = file_get_contents('http://' . $address . '/?page=dashboard', false, $context);
            if ($page === false || str_contains($page, 'data-mail-feedback-success')
                || !str_contains($page, 'Die offene Anfrage wurde gelöscht.')) {
                throw new RuntimeException('Request deletion must show inline feedback without a mail dialog.');
            }
        }
    }
    echo "Booking timing HTTP checks passed.\n";
} finally {
    proc_terminate($process);
    proc_close($process);
}
