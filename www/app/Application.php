<?php
declare(strict_types=1);

namespace App;

use PDOException;
use RuntimeException;
use Throwable;

final class Application
{
    private AuthService $auth;
    private UserService $users;
    private ResourceService $resources;
    private TeamService $teams;
    private BookingTypeService $bookingTypes;
    private BookingService $bookings;
    private BookingNotificationService $notifications;
    private SpielplusNotificationService $spielplusNotifications;
    private DatabaseSetup $databaseSetup;
    private string $csrf;

    public function __construct(
        private readonly Config $config,
        private readonly \PDO $pdo
    ) {
        $this->databaseSetup = new DatabaseSetup($pdo);
        $mailer = new Mailer($config);
        $this->auth = new AuthService($pdo);
        $this->users = new UserService($pdo, $mailer, $config);
        $this->resources = new ResourceService($pdo);
        $this->teams = new TeamService($pdo);
        $this->bookingTypes = new BookingTypeService($pdo);
        $this->notifications = new BookingNotificationService($pdo, $mailer, $config);
        $this->spielplusNotifications = new SpielplusNotificationService($pdo, $mailer);
        $this->bookings = new BookingService($pdo, $mailer, $config, $this->bookingTypes);
        $this->csrf = Security::csrfToken();
    }

    public function run(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header('Cache-Control: no-store');

        try {
            $setupRequired = !$this->databaseSetup->status()['schema_complete']
                || !$this->initialAdminExists();
            if ($setupRequired) {
                if (isset($_GET['api'])) {
                    header('Content-Type: application/json; charset=utf-8');
                    http_response_code(503);
                    echo json_encode(['error' => 'Die Ersteinrichtung muss zuerst abgeschlossen werden.'], JSON_THROW_ON_ERROR);
                    return;
                }
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                    if ((string) ($_GET['action'] ?? '') !== 'setup') {
                        $this->redirect('/?page=setup');
                    }
                } elseif ((string) ($_GET['page'] ?? '') !== 'setup') {
                    $this->redirect('/?page=setup');
                }
            }

            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
                && (string) ($_GET['page'] ?? '') === 'registration-access') {
                $this->auth->validateRegistrationAccessToken((string) ($_GET['token'] ?? ''));
                $this->redirect('/?page=registrations');
            }

            if ((string) ($_GET['page'] ?? '') === 'booking-access') {
                $occurrenceId = $this->auth->authenticateBookingAccessToken(
                    (string) ($_GET['token'] ?? '')
                );
                $user = $this->auth->currentUser();
                if ($user === null) {
                    throw new RuntimeException('Das Benutzerkonto ist nicht mehr aktiv.');
                }
                [$target, $warning] = $this->bookingTarget($occurrenceId, $user);
                $_SESSION['_flash'] = $warning ?? [
                    'type' => 'success',
                    'message' => 'Du bist als ' . ($user['email'] ?: $user['username']) . ' angemeldet.',
                ];
                $this->redirect($target);
            }

            // Target of push notifications delivered before they carried an access token.
            if ((string) ($_GET['page'] ?? '') === 'booking-open') {
                $user = $this->auth->currentUser();
                if ($user === null) {
                    $_SESSION['_login_destination'] = $this->loginDestination($_GET);
                    $this->redirect('/?page=login');
                }
                $occurrenceId = filter_var($_GET['request_id'] ?? null, FILTER_VALIDATE_INT);
                [$target, $warning] = $this->bookingTarget($occurrenceId === false ? null : $occurrenceId, $user);
                if ($warning !== null) {
                    $_SESSION['_flash'] = $warning;
                }
                $this->redirect($target);
            }

            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
                && in_array((string) ($_GET['page'] ?? ''), ['invite', 'reset'], true)) {
                $this->auth->prepareEmailAction(
                    (string) $_GET['page'],
                    (string) ($_GET['token'] ?? '')
                );
                $this->csrf = Security::csrfToken();
            }

            if (isset($_GET['api'])) {
                $this->handleApi((string) $_GET['api']);
                return;
            }

            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
                && (string) ($_GET['pdf'] ?? '') === 'cabin-calendar') {
                $this->sendCabinCalendarPdf();
                return;
            }

            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                $this->handleAction((string) ($_GET['action'] ?? ''));
                return;
            }

            $this->renderPage((string) ($_GET['page'] ?? 'calendar'));
        } catch (Throwable $exception) {
            if ((string) ($_GET['pdf'] ?? '') === 'cabin-calendar') {
                if ($exception instanceof \InvalidArgumentException) {
                    http_response_code(400);
                    header('Content-Type: text/plain; charset=utf-8');
                    echo $exception->getMessage();
                    return;
                }
                error_log('Cabin calendar PDF failed: ' . $exception->getMessage());
                http_response_code(500);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Die PDF-Datei konnte nicht erstellt werden.';
                return;
            }
            if (isset($_GET['api'])) {
                $this->jsonError($exception);
                return;
            }

            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                if (in_array((string) ($_GET['page'] ?? ''), ['booking-access', 'registration-access', 'invite', 'reset'], true)) {
                    if (!$exception instanceof RuntimeException) {
                        error_log('Booking access link failed: ' . $exception->getMessage());
                    }
                    $_SESSION['_flash'] = [
                        'type' => 'danger',
                        'message' => 'Der Link ist ungültig oder abgelaufen.',
                    ];
                    $this->redirect('/?page=login');
                }
                if (!$exception instanceof RuntimeException && !$exception instanceof \InvalidArgumentException) {
                    error_log('Application page failed: ' . $exception->getMessage());
                    http_response_code(500);
                    echo '<!doctype html><html lang="de"><meta charset="utf-8"><title>Fehler</title><body><h1>Die Seite konnte nicht geladen werden.</h1></body></html>';
                    return;
                }
                $currentUser = $this->auth->currentUser();
                if ($currentUser === null) {
                    $destination = $this->loginDestination($_GET);
                    if ($destination !== null) {
                        $_SESSION['_login_destination'] = $destination;
                    }
                    $this->redirect('/?page=login');
                }
                http_response_code(403);
                echo Views::layout(
                    'Zugriff verweigert',
                    '<section class="panel-card p-4"><h1 class="h3">Zugriff verweigert</h1><p>Für diese Funktion fehlen die Rechte.</p></section>',
                    $currentUser,
                    $this->csrf,
                    $this->config->get('APP_URL')
                );
                return;
            }

            if ($exception instanceof RuntimeException || $exception instanceof \InvalidArgumentException) {
                $_SESSION['_flash'] = ['type' => 'danger', 'message' => $exception->getMessage()];
            } else {
                error_log('Application request failed: ' . $exception->getMessage());
                $_SESSION['_flash'] = ['type' => 'danger', 'message' => 'Die Anfrage konnte nicht verarbeitet werden.'];
            }

            $target = match ((string) ($_GET['action'] ?? '')) {
                'login' => '/?page=login',
                'register' => '/?page=register',
                'registration-approve', 'registration-reject' => '/?page=registrations',
                'setup' => '/?page=setup',
                'invite-accept' => '/?page=invite&token=' . rawurlencode((string) ($_POST['token'] ?? '')),
                'password-request' => '/?page=forgot',
                'password-reset' => '/?page=reset&token=' . rawurlencode((string) ($_POST['token'] ?? '')),
                'user-invite' => '/?page=users&form=invite',
                'user-create' => '/?page=users&form=create',
                'profile-update' => '/',
                'push-settings-update' => '/',
                'profile-password' => '/',
                'user-update', 'user-password', 'user-role', 'user-deactivate', 'user-delete' => '/?page=users',
                'resource-save' => trim((string) ($_POST['id'] ?? '')) === ''
                    ? $this->resourceReturnUrl() . '&form=create'
                    : $this->resourceReturnUrl(),
                'resource-active', 'resource-delete' => $this->resourceReturnUrl(),
                'team-save' => trim((string) ($_POST['id'] ?? '')) === '' ? '/?page=teams&form=create' : '/?page=teams',
                'team-users-save', 'teams-table-save', 'team-active', 'team-delete' => '/?page=teams',
                'booking-type-save', 'booking-type-status', 'booking-type-remove' => '/?page=booking-types',
                'database-migrate', 'system-settings-save' => '/?page=system-settings',
                'functional-settings-save' => '/?page=functional-settings&group='
                    . rawurlencode((string) ($_POST['group'] ?? 'booking')),
                'spielplus-mappings-clear' => '/?page=functional-settings&group=spielplus',
                'spielplus-preview', 'spielplus-import' => '/?page=spielplus',
                'booking-approve', 'booking-reject', 'booking-delete', 'booking-change-delete', 'request-edit' => '/?page=dashboard',
                default => '/',
            };
            $this->redirect($target);
        }
    }

    private function sendCabinCalendarPdf(): void
    {
        if ($this->auth->currentUser() === null) {
            $this->redirect('/?page=login');
            return;
        }

        $start = $this->parseCabinPdfDateTime($_GET['start'] ?? null);
        $end = $this->parseCabinPdfDateTime($_GET['end'] ?? null);
        $duration = $end->getTimestamp() - $start->getTimestamp();
        if ($duration <= 0 || $duration > 8 * 24 * 60 * 60) {
            throw new \InvalidArgumentException('Der PDF-Zeitraum muss höchstens eine Woche umfassen.');
        }
        $format = $_GET['format'] ?? 'standard';
        if (!is_string($format) || !in_array($format, ['standard', 'tournament'], true)) {
            throw new \InvalidArgumentException('Das PDF-Format ist ungültig.');
        }

        $events = $this->bookings->events(
            $start->format(DATE_ATOM),
            $end->format(DATE_ATOM),
            'cabin',
            false,
            false,
            null,
            true
        );
        $pdf = CabinCalendarPdf::render($events, $format, $start, $end);
        $localStart = $start->setTimezone(new \DateTimeZone('Europe/Berlin'));
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="kabinenbelegung-'
            . ($format === 'tournament' ? 'turnier-' : '') . $localStart->format('Y-m-d') . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
    }

    private function parseCabinPdfDateTime(mixed $value): \DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException('Der PDF-Zeitraum ist ungültig.');
        }
        $date = \DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s.v\Z',
            $value,
            new \DateTimeZone('UTC')
        );
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new \InvalidArgumentException('Der PDF-Zeitraum ist ungültig.');
        }

        return $date;
    }

    private function handleApi(string $api): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        if ($api === 'push-key' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $actor = $this->requireUser();
            if (!(bool) $actor['is_beta_user']) {
                throw new RuntimeException('Push-Benachrichtigungen sind nur für Beta-Benutzer verfügbar.');
            }
            echo json_encode(['publicKey' => (new PushService($this->pdo, $this->config))->publicKey()], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'push-devices' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $actor = $this->requireUser();
            if (!(bool) $actor['is_beta_user']) {
                throw new RuntimeException('Push-Benachrichtigungen sind nur für Beta-Benutzer verfügbar.');
            }
            echo json_encode(['devices' => (new PushService($this->pdo, $this->config))->devices((int) $actor['id'])], JSON_THROW_ON_ERROR);
            return;
        }

        if (in_array($api, ['push-subscribe', 'push-unsubscribe', 'push-status', 'push-device-remove'], true)
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Security::verifyCsrf($_POST['_csrf'] ?? null);
            $actor = $this->requireUser();
            $push = new PushService($this->pdo, $this->config);
            if ($api === 'push-status') {
                if (!(bool) $actor['is_beta_user']) {
                    throw new RuntimeException('Push-Benachrichtigungen sind nur für Beta-Benutzer verfügbar.');
                }
                $id = $push->subscriptionId((int) $actor['id'], (string) ($_POST['endpoint'] ?? ''));
                echo json_encode(['registered' => $id !== null, 'device_id' => $id], JSON_THROW_ON_ERROR);
                return;
            }
            if ($api === 'push-device-remove') {
                if (!(bool) $actor['is_beta_user']) {
                    throw new RuntimeException('Push-Benachrichtigungen sind nur für Beta-Benutzer verfügbar.');
                }
                $push->removeDevice((int) $actor['id'], $this->positiveId($_POST['id'] ?? null));
                echo json_encode(['success' => true], JSON_THROW_ON_ERROR);
                return;
            }
            if ($api === 'push-subscribe') {
                if (!(bool) $actor['is_beta_user']) {
                    throw new RuntimeException('Push-Benachrichtigungen sind nur für Beta-Benutzer verfügbar.');
                }
                $data = json_decode((string) ($_POST['subscription'] ?? ''), true, 8, JSON_THROW_ON_ERROR);
                if (!is_array($data)) {
                    throw new RuntimeException('Die Push-Anmeldung ist ungültig.');
                }
                $push->subscribe((int) $actor['id'], $data, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            } else {
                $push->unsubscribe((int) $actor['id'], (string) ($_POST['endpoint'] ?? ''));
            }
            echo json_encode(['success' => true], JSON_THROW_ON_ERROR);
            return;
        }

        if (in_array($api, ['system-settings-database-test', 'system-settings-database-save',
            'system-settings-mail-test', 'system-settings-mail-save'], true)
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Security::verifyCsrf($_POST['_csrf'] ?? null);
            $this->requireRole(['admin']);
            $settings = new SystemSettings($this->config);
            if ($api === 'system-settings-database-test') {
                $settings->testDatabase($_POST);
                $message = 'Die Datenbankverbindung wurde erfolgreich geprüft. Die Einstellungen wurden nicht gespeichert.';
            } elseif ($api === 'system-settings-mail-test') {
                $recipient = $_POST['MAIL_TEST_RECIPIENT'] ?? '';
                if (!is_string($recipient)) {
                    throw new RuntimeException('Bitte gib eine gültige E-Mail-Adresse für die Test-E-Mail ein.');
                }
                $settings->testMail($_POST, $recipient);
                $message = 'Die Test-E-Mail wurde übergeben. Bitte prüfe den Posteingang; die Einstellungen wurden nicht gespeichert.';
            } else {
                $group = $api === 'system-settings-database-save' ? 'database' : 'mail';
                $savedValues = $settings->save($group, $_POST);
                $message = $group === 'database'
                    ? 'Die Datenbankeinstellungen wurden gespeichert.'
                    : 'Die E-Mail-Einstellungen wurden gespeichert.';
            }
            echo json_encode([
                'success' => true,
                'message' => $message,
                'values' => $savedValues ?? null,
            ], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'spielplus-team-create' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Security::verifyCsrf($_POST['_csrf'] ?? null);
            $this->requireRole(['admin', 'manager']);
            $name = $_POST['name'] ?? null;
            if (!is_string($name)) {
                throw new RuntimeException('Bitte gib einen Mannschaftsnamen ein.');
            }
            $teamId = $this->teams->save(null, $name, true, []);
            $statement = $this->pdo->prepare('SELECT id, name FROM teams WHERE id = ? AND is_active = 1');
            $statement->execute([$teamId]);
            $team = $statement->fetch();
            if ($team === false) {
                throw new RuntimeException('Die Mannschaft konnte nicht geladen werden.');
            }
            echo json_encode(['success' => true, 'team' => $team], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'spielplus-mapping' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Security::verifyCsrf($_POST['_csrf'] ?? null);
            $this->requireRole(['admin', 'manager']);
            $rows = $_SESSION['_spielplus_rows'] ?? null;
            $key = $_POST['team_key'] ?? null;
            $ids = $_POST['resource_ids'] ?? [];
            if (!is_array($rows) || !is_string($key) || !is_array($ids)) {
                throw new RuntimeException('Die Platzauswahl oder Vorschau ist ungültig.');
            }
            $importer = new SpielplusImport($this->pdo, $this->bookings);
            $before = $importer->classify($rows);
            $previews = $importer->saveMapping(
                $before, $key, $ids, $_POST['warmup'] ?? null, $_POST['duration'] ?? null, $_POST['team_id'] ?? null
            );
            $after = $importer->classify($rows);
            $refresh = false;
            foreach ($after as $index => $row) {
                if ($row['status'] !== $before[$index]['status']
                    || ($row['changes'] ?? []) !== ($before[$index]['changes'] ?? [])) {
                    $refresh = true;
                    break;
                }
            }
            if ($refresh) {
                $selected = $_POST['selected_games'] ?? [];
                if (!is_array($selected)) {
                    throw new RuntimeException('Die Spielauswahl ist ungültig.');
                }
                $selected = array_values(array_filter($selected, 'is_string'));
                foreach ($after as $index => $row) {
                    if ($row['status'] === 'Geändert' && $before[$index]['status'] === 'Bereits importiert') {
                        $selected[] = (string) $index;
                    }
                }
                $_SESSION['_spielplus_rows'] = $after;
                $_SESSION['_spielplus_selection'] = array_values(array_unique($selected));
            }
            if (isset($_SESSION['_spielplus_mapping']) && is_array($_SESSION['_spielplus_mapping'])) {
                $_SESSION['_spielplus_mapping'][$key] = $ids;
            }
            echo json_encode(['success' => true, 'previews' => $previews, 'refresh' => $refresh], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'events' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $user = $this->auth->currentUser();
            if ((string) ($_GET['type'] ?? '') === 'cabin' && $user === null) {
                http_response_code(401);
                echo json_encode(['error' => 'Bitte melde dich an, um die Kabinenbelegung zu sehen.'], JSON_THROW_ON_ERROR);
                return;
            }
            $includePrivate = $user !== null && in_array($user['role'], ['admin', 'manager'], true);
            echo json_encode(
                $this->bookings->events(
                    (string) ($_GET['start'] ?? ''),
                    (string) ($_GET['end'] ?? ''),
                    (string) ($_GET['type'] ?? ''),
                    $includePrivate,
                    $user !== null,
                    $user,
                    $user !== null,
                    isset($_GET['focus_request']) ? $this->positiveId($_GET['focus_request']) : null
                ),
                JSON_THROW_ON_ERROR
            );
            return;
        }

        if ($api === 'resources' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $resources = array_values(array_filter(
                $this->resources->all(),
                static fn(array $resource): bool => in_array($resource['type'], ['pitch', 'bus', 'cabin'], true)
            ));
            echo json_encode([
                'resources' => array_map(static fn(array $resource): array => [
                    'id' => (int) $resource['id'],
                    'type' => $resource['type'],
                    'category_name' => $resource['category_name'],
                    'name' => $resource['name'],
                    'is_standard_cabin' => (bool) $resource['is_standard_cabin'],
                ], $resources),
            ], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'recurrence-preview' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $actor = $this->requireRole(['admin', 'manager', 'trainer']);
            echo json_encode(['last_date' => $this->bookings->previewRecurrence($_GET, $actor)], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'resource-reorder' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Security::verifyCsrf($_POST['_csrf'] ?? null);
            $this->requireRole(['admin']);
            $resourceIds = $_POST['resource_ids'] ?? null;
            if (!is_array($resourceIds)) {
                throw new RuntimeException('Die Ressourcenreihenfolge ist ungültig.');
            }
            $this->resources->reorder((string) ($_POST['category'] ?? ''), $resourceIds);
            echo json_encode(['success' => true], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'team-reorder' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Security::verifyCsrf($_POST['_csrf'] ?? null);
            $this->requireRole(['admin', 'manager']);
            $teamIds = $_POST['team_ids'] ?? null;
            if (!is_array($teamIds)) {
                throw new RuntimeException('Die Mannschaftsreihenfolge ist ungültig.');
            }
            $this->teams->reorder($teamIds);
            echo json_encode(['success' => true], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'spielplus-team-settings' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $this->requireRole(['admin', 'manager']);
            echo json_encode([
                'teams' => array_map(
                    static fn(array $team): array => [
                        'id' => (int) $team['id'],
                        'name' => (string) $team['name'],
                        'spielplus_matches' => (bool) $team['spielplus_matches'],
                        'official_referee' => (bool) $team['official_referee'],
                    ],
                    $this->teams->managementOverview()
                ),
            ], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'booking-create' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Security::verifyCsrf($_POST['_csrf'] ?? null);
            $actor = $this->requireUser();
            // Temporary timing diagnostics for slow booking requests.
            $timings = [];
            $timings['startup'] = max(0, (microtime(true) - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000);
            $result = $this->bookings->create($_POST, $actor, $timings);
            $includeClosedRequests = ($_POST['show_all_requests'] ?? '') === '1';
            $phaseStart = hrtime(true);
            $requestPage = $actor['role'] === 'trainer'
                ? $this->bookings->requestPageForOccurrence(
                    $result['occurrence_id'],
                    $actor,
                    $includeClosedRequests
                )
                : null;
            $timings['pagination'] = (hrtime(true) - $phaseStart) / 1e6;
            header('Server-Timing: ' . implode(', ', array_map(
                static fn(string $name, float $duration): string => $name . ';dur=' . number_format($duration, 2, '.', ''),
                array_keys($timings),
                array_values($timings)
            )));
            echo json_encode([
                'pending' => $actor['role'] === 'trainer',
                'occurrence_id' => $result['occurrence_id'],
                'request_page' => $requestPage,
                'occurrence_count' => $result['occurrence_count'],
                'mail_errors' => $result['mail_errors'],
            ], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'request-edit' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Security::verifyCsrf($_POST['_csrf'] ?? null);
            $actor = $this->requireRole(['admin', 'manager', 'trainer']);
            $result = $this->bookings->editPendingRequest(
                $this->positiveId($_POST['occurrence_id'] ?? null),
                $_POST,
                $actor,
                ($_POST['approve'] ?? '') === '1'
            );
            echo json_encode($result, JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'booking-notifications-preview' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $this->requireRole(['admin', 'manager']);
            echo json_encode([
                'emails' => array_merge(
                    $this->notifications->manualDeliveryPreview(),
                    $this->spielplusNotifications->manualDeliveryPreview()
                ),
            ], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'mail-count' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $this->requireRole(['admin', 'manager']);
            echo json_encode(['pending_mail_count' => $this->pendingMailCount()], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'request-dashboard' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $actor = $this->requireRole(['admin', 'manager', 'trainer']);
            $includeClosedRequests = ($_GET['requests'] ?? '') === 'all';
            $requestPage = filter_var($_GET['requests_page'] ?? 1, FILTER_VALIDATE_INT);
            $requestPage = $requestPage === false || $requestPage < 1 ? 1 : $requestPage;
            $focusRequest = filter_var($_GET['request_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $requestListing = $this->bookings->requests(
                $actor, $includeClosedRequests, $requestPage, 10, $focusRequest === false ? null : $focusRequest
            );
            $requestBaseUrl = ($_GET['page'] ?? '') === 'dashboard' ? '/?page=dashboard' : '/';
            $assignedTeams = $this->teams->forUser((int) $actor['id']);
            echo json_encode([
                'html' => Views::dashboard(
                    $actor,
                    $requestListing['items'],
                    $this->csrf,
                    '',
                    true,
                    $includeClosedRequests,
                    $requestListing['page'],
                    $requestListing['total'],
                    $requestListing['page_count'],
                    $requestListing['page_size'],
                    $requestBaseUrl,
                    $this->bookings->changeRequests($actor, $includeClosedRequests),
                    $assignedTeams
                ),
            ], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'request-details' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $actor = $this->requireRole(['admin', 'manager', 'trainer']);
            echo json_encode($this->bookings->editablePendingRequest(
                $this->positiveId($_GET['occurrence_id'] ?? null), $actor,
                ($_GET['scope'] ?? '') === 'all' ? 'all' : 'one'
            ), JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'booking-details' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $actor = $this->requireRole(['admin', 'manager', 'trainer']);
            echo json_encode($this->bookings->editableOccurrence(
                $this->positiveId($_GET['occurrence_id'] ?? null), $actor,
                (string) ($_GET['scope'] ?? 'one')
            ), JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'booking-link-details' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $actor = $this->requireRole(['admin', 'manager', 'trainer']);
            echo json_encode([
                'request' => $this->bookings->bookingLinkDetails(
                    $this->positiveId($_GET['occurrence_id'] ?? null), $actor
                ),
            ], JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'booking-edit' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Security::verifyCsrf($_POST['_csrf'] ?? null);
            $actor = $this->requireRole(['admin', 'manager']);
            $result = $this->bookings->editOccurrence(
                $this->positiveId($_POST['occurrence_id'] ?? null),
                $_POST,
                $actor
            );
            echo json_encode($result, JSON_THROW_ON_ERROR);
            return;
        }

        if ($api === 'confirmed-change-request' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Security::verifyCsrf($_POST['_csrf'] ?? null);
            $actor = $this->requireRole(['trainer']);
            echo json_encode($this->bookings->requestConfirmedChange(
                $this->positiveId($_POST['occurrence_id'] ?? null), $_POST, $actor
            ), JSON_THROW_ON_ERROR);
            return;
        }

        http_response_code(404);
        echo json_encode(['error' => 'API-Endpunkt nicht gefunden.'], JSON_THROW_ON_ERROR);
    }

    private function handleAction(string $action): void
    {
        Security::verifyCsrf($_POST['_csrf'] ?? null);

        switch ($action) {
            case 'functional-settings-save':
                $this->requireRole(['admin']);
                $group = (string) ($_POST['group'] ?? '');
                $_SESSION['_functional_settings_input'] = $_POST;
                $functionalSettings = new FunctionalSettings($this->pdo);
                if (in_array($group, ['booking', 'spielplus'], true)) {
                    $functionalSettings->saveBookingSection($group, $_POST);
                } else {
                    $functionalSettings->save($group, $_POST);
                }
                unset($_SESSION['_functional_settings_input']);
                $_SESSION['_flash'] = ['type' => 'info', 'message' => 'Die Einstellungen wurden gespeichert.'];
                $this->redirect('/?page=functional-settings&group=' . rawurlencode($group));

            case 'spielplus-mappings-clear':
                $this->requireRole(['admin']);
                (new SpielplusImport($this->pdo, $this->bookings))->clearMappings();
                unset($_SESSION['_spielplus_rows'], $_SESSION['_spielplus_mapping'],
                    $_SESSION['_spielplus_selection'], $_SESSION['_spielplus_filename']);
                $_SESSION['_flash'] = ['type' => 'info', 'message' => 'Die SpielPlus-Importeinstellungen wurden gelöscht.'];
                $this->redirect('/?page=functional-settings&group=spielplus');

            case 'database-migrate':
                $this->requireRole(['admin']);
                $pendingCount = $this->databaseSetup->migrationStatus()['pending_count'];
                $this->databaseSetup->migrate();
                $remainingCount = $this->databaseSetup->migrationStatus()['pending_count'];
                if ($remainingCount !== 0) {
                    throw new RuntimeException('Nicht alle Datenbankmigrationen konnten ausgeführt werden.');
                }
                $appliedCount = $pendingCount - $remainingCount;
                $_SESSION['_flash'] = [
                    'type' => 'info',
                    'message' => $appliedCount === 0
                        ? 'Das Datenbankschema ist aktuell.'
                        : $appliedCount . ' ausstehende Datenbankmigration(en) wurden ausgeführt.',
                ];
                $this->redirect('/?page=system-settings');

            case 'system-settings-save':
                $this->requireRole(['admin']);
                $settings = new SystemSettings($this->config);
                $input = $_POST;
                unset($input['DB_PASSWORD'], $input['MAIL_PASSWORD'], $input['_csrf']);
                $_SESSION['_system_settings_input'] = $input;
                $settings->save('application', $_POST);
                unset($_SESSION['_system_settings_input']);
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Die Systemeinstellungen wurden gespeichert.'];
                $this->redirect('/?page=system-settings');

            case 'spielplus-preview':
                $this->requireRole(['admin', 'manager']);
                unset($_SESSION['_spielplus_rows'], $_SESSION['_spielplus_mapping'], $_SESSION['_spielplus_selection'], $_SESSION['_spielplus_filename']);
                $file = $_FILES['spielplan'] ?? null;
                if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                    || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
                    throw new RuntimeException('Die Datei konnte nicht hochgeladen werden. Bitte wähle eine CSV-Datei bis 2 MB aus.');
                }
                if (($file['size'] ?? 0) > 2097152) {
                    throw new RuntimeException('Die Datei darf höchstens 2 MB groß sein.');
                }
                $contents = file_get_contents($file['tmp_name']);
                if ($contents === false) {
                    throw new RuntimeException('Die Datei konnte nicht gelesen werden.');
                }
                $_SESSION['_spielplus_rows'] = SpielplusImport::parse($contents);
                $filename = is_string($file['name'] ?? null) ? $file['name'] : '';
                $_SESSION['_spielplus_filename'] = basename(str_replace('\\', '/', $filename));
                $this->redirect('/?page=spielplus');

            case 'spielplus-import':
                $actor = $this->requireRole(['admin', 'manager']);
                $rows = $_SESSION['_spielplus_rows'] ?? null;
                $mapping = $_POST['mapping'] ?? [];
                $selection = $_POST['selected_games'] ?? [];
                if (!is_array($rows) || !is_array($mapping) || !is_array($selection)) {
                    throw new RuntimeException('Bitte lade zuerst eine SpielPlus-Datei zur Vorschau hoch.');
                }
                $_SESSION['_spielplus_mapping'] = $mapping;
                $_SESSION['_spielplus_selection'] = array_values(array_filter($selection, 'is_string'));
                $count = (new SpielplusImport($this->pdo, $this->bookings))->import($rows, $mapping, $actor, $selection);
                unset($_SESSION['_spielplus_rows'], $_SESSION['_spielplus_mapping'], $_SESSION['_spielplus_selection'], $_SESSION['_spielplus_filename']);
                $_SESSION['_flash'] = ['type' => 'info', 'message' => $count . ' Spiele wurden importiert oder aktualisiert.'];
                $this->redirect('/?page=spielplus');

            case 'register':
                if ($this->auth->currentUser() !== null) {
                    throw new RuntimeException('Bitte melde dich vor der Registrierung ab.');
                }
                $input = [];
                foreach (['email', 'username', 'name'] as $field) {
                    $input[$field] = is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
                }
                $input['team_ids'] = $this->postedIds('team_ids');
                try {
                    $mailErrors = $this->users->register(
                        $input['email'],
                        $input['username'],
                        $input['name'],
                        '',
                        $input['team_ids']
                    );
                } catch (Throwable $exception) {
                    $_SESSION['_registration_input'] = $input;
                    throw $exception;
                }
                unset($_SESSION['_registration_input']);
                $_SESSION['_flash'] = [
                    'type' => $mailErrors === [] ? 'info' : 'warning',
                    'message' => 'Deine Registrierung wurde eingereicht. Nach der Freigabe erhältst du eine E-Mail zur Einrichtung deines Kontos.'
                        . ($mailErrors === [] ? '' : ' Nicht alle Administratoren konnten per E-Mail benachrichtigt werden. Bitte kontaktiere einen Verwalter oder Admin.'),
                ];
                $this->redirect('/?page=login');

            case 'registration-approve':
                $actor = $this->requireRole(['admin', 'manager']);
                $this->users->approveRegistration($this->positiveId($_POST['id'] ?? null), (string) ($_POST['role'] ?? ''), $actor);
                $_SESSION['_flash'] = ['type' => 'info', 'message' => 'Die Registrierung wurde freigegeben und die Einladung versendet.'];
                $this->redirect('/?page=registrations');

            case 'registration-reject':
                $this->requireRole(['admin', 'manager']);
                $this->users->rejectRegistration($this->positiveId($_POST['id'] ?? null));
                $_SESSION['_flash'] = ['type' => 'info', 'message' => 'Die Registrierung wurde abgelehnt und die Benachrichtigung versendet.'];
                $this->redirect('/?page=registrations');

            case 'login':
                if (!$this->auth->authenticate(
                    (string) ($_POST['identifier'] ?? ''),
                    (string) ($_POST['password'] ?? ''),
                    ($_POST['remember'] ?? '') === '1'
                )) {
                    throw new RuntimeException('Benutzername, E-Mail-Adresse oder Passwort ist nicht korrekt.');
                }
                $destination = $_SESSION['_login_destination'] ?? [];
                unset($_SESSION['_login_destination']);
                $destination = is_array($destination) ? $this->loginDestination($destination) : null;
                $this->redirect($destination === null ? '/' : '/?' . http_build_query($destination));

            case 'logout':
                $this->auth->logout();
                $this->redirect('/');

            case 'setup':
                $status = $this->databaseSetup->status();
                $adminExists = $this->initialAdminExists();
                if ($adminExists) {
                    if ($status['schema_complete']) {
                        throw new RuntimeException('Der erste Administrator wurde bereits eingerichtet.');
                    }
                    if ((string) ($_POST['schema_action'] ?? '') !== 'keep') {
                        throw new RuntimeException('Bei einem vorhandenen Administratorkonto dürfen Tabellen nur ergänzt, nicht neu angelegt werden.');
                    }

                    $this->databaseSetup->initialize(false);
                    $_SESSION['_flash'] = $this->setupCompletionFlash(
                        'Das Datenbankschema wurde ergänzt. Melde dich mit deinem Administratorkonto an.'
                    );
                    $this->redirect('/?page=login');
                }

                AuthService::normalizeOptionalEmail((string) ($_POST['email'] ?? ''));
                AuthService::normalizeUsername((string) ($_POST['username'] ?? ''));
                AuthService::validateName((string) ($_POST['name'] ?? ''));
                if ((string) ($_POST['password'] ?? '') !== (string) ($_POST['password_confirmation'] ?? '')) {
                    throw new RuntimeException('Die beiden Passwörter stimmen nicht überein.');
                }
                AuthService::validatePassword((string) ($_POST['password'] ?? ''));

                $schemaAction = (string) ($_POST['schema_action'] ?? '');
                if (!in_array($schemaAction, ['keep', 'recreate'], true)) {
                    throw new RuntimeException('Die gewählte Datenbankaktion ist ungültig.');
                }
                if ($schemaAction === 'recreate') {
                    if ($status['existing_table_count'] === 0) {
                        throw new RuntimeException('Es wurden keine vorhandenen Anwendungstabellen gefunden. Bitte lade die Seite neu.');
                    }
                    if ((string) ($_POST['confirm_recreate'] ?? '') !== '1') {
                        throw new RuntimeException('Bitte bestätige den Neuaufbau der Anwendungstabellen.');
                    }
                }
                if (!$status['schema_complete'] || $schemaAction === 'recreate') {
                    $this->databaseSetup->initialize($schemaAction === 'recreate');
                }

                $this->auth->createInitialAdmin(
                    (string) ($_POST['email'] ?? ''),
                    (string) ($_POST['username'] ?? ''),
                    (string) ($_POST['name'] ?? ''),
                    (string) ($_POST['password'] ?? ''),
                    (string) ($_POST['team_name'] ?? '')
                );
                $this->auth->loginAfterSetup((string) $_POST['username']);
                $_SESSION['_flash'] = $this->setupCompletionFlash('Das Administratorkonto wurde eingerichtet.');
                $this->redirect('/');

            case 'invite-accept':
                if ((string) ($_POST['password'] ?? '') !== (string) ($_POST['password_confirmation'] ?? '')) {
                    throw new RuntimeException('Die beiden Passwörter stimmen nicht überein.');
                }
                $recipientId = $this->users->acceptInvitation((string) ($_POST['token'] ?? ''), (string) ($_POST['password'] ?? ''));
                $this->auth->loginAfterEmailVerification($recipientId);
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Dein Konto ist eingerichtet. Du bist jetzt angemeldet.'];
                $this->redirect('/?page=dashboard');

            case 'password-request':
                $this->users->requestPasswordReset((string) ($_POST['email'] ?? ''));
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Falls ein aktives Konto zu dieser Adresse existiert, wurde ein Link versendet.'];
                $this->redirect('/?page=forgot');

            case 'password-reset':
                if ((string) ($_POST['password'] ?? '') !== (string) ($_POST['password_confirmation'] ?? '')) {
                    throw new RuntimeException('Die beiden Passwörter stimmen nicht überein.');
                }
                $recipientId = $this->users->resetPassword((string) ($_POST['token'] ?? ''), (string) ($_POST['password'] ?? ''));
                $this->auth->loginAfterEmailVerification($recipientId);
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Das Passwort wurde geändert. Du bist jetzt angemeldet.'];
                $this->redirect('/?page=dashboard');

            case 'user-invite':
                $this->requireRole(['admin']);
                $this->users->invite(
                    (string) ($_POST['email'] ?? ''),
                    (string) ($_POST['username'] ?? ''),
                    (string) ($_POST['name'] ?? ''),
                    (string) ($_POST['role'] ?? ''),
                    '',
                    $this->postedIds('team_ids'),
                    !isset($_POST['booking_notifications_present']) || isset($_POST['booking_notifications_enabled'])
                );
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Die Einladung wurde versendet.'];
                $this->redirect('/?page=users');

            case 'user-create':
                $this->requireRole(['admin']);
                $this->users->createWithoutEmail(
                    (string) ($_POST['username'] ?? ''),
                    (string) ($_POST['name'] ?? ''),
                    (string) ($_POST['role'] ?? ''),
                    (string) ($_POST['password'] ?? ''),
                    (string) ($_POST['password_confirm'] ?? ''),
                    '',
                    $this->postedIds('team_ids'),
                    !isset($_POST['booking_notifications_present']) || isset($_POST['booking_notifications_enabled'])
                );
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Der Benutzer ohne E-Mail-Adresse wurde angelegt.'];
                $this->redirect('/?page=users');

            case 'profile-update':
                $actor = $this->requireUser();
                $this->users->updateOwnProfile(
                    (int) $actor['id'],
                    (string) ($_POST['email'] ?? ''),
                    (string) ($_POST['name'] ?? ''),
                    '',
                    $this->postedIds('team_ids'),
                    isset($_POST['booking_notifications_present']) ? isset($_POST['booking_notifications_enabled']) : null
                );
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Deine Daten wurden gespeichert.'];
                $this->redirect('/');

            case 'push-settings-update':
                $actor = $this->requireUser();
                if (empty($actor['is_beta_user'])) {
                    throw new RuntimeException('Push-Benachrichtigungen sind nur für Beta-Benutzer verfügbar.');
                }
                $this->users->updateOwnPushNotifications((int) $actor['id'], isset($_POST['push_notifications_enabled']));
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Deine Push-Einstellungen wurden gespeichert.'];
                $this->redirect('/');

            case 'user-password':
                $this->requireRole(['admin']);
                $this->users->setPassword(
                    $this->positiveId($_POST['id'] ?? null),
                    (string) ($_POST['password'] ?? ''),
                    (string) ($_POST['password_confirm'] ?? '')
                );
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Das Passwort wurde geändert.'];
                $this->redirect('/?page=users');

            case 'profile-password':
                $actor = $this->requireUser();
                $this->users->changeOwnPassword(
                    (int) $actor['id'],
                    (string) ($_POST['current_password'] ?? ''),
                    (string) ($_POST['password'] ?? ''),
                    (string) ($_POST['password_confirm'] ?? '')
                );
                $this->auth->refreshPasswordSession((int) $actor['id']);
                $_SESSION['_flash'] = ['type' => 'info', 'message' => 'Das Passwort wurde geändert.'];
                $this->redirect('/');

            case 'user-update':
                $actor = $this->requireRole(['admin']);
                $this->users->updateDetails(
                    $this->positiveId($_POST['id'] ?? null),
                    (string) ($_POST['email'] ?? ''),
                    (string) ($_POST['name'] ?? ''),
                    (string) ($_POST['role'] ?? ''),
                    (string) ($_POST['status'] ?? ''),
                    (int) $actor['id'],
                    '',
                    $this->postedIds('team_ids'),
                    isset($_POST['booking_notifications_present']) ? isset($_POST['booking_notifications_enabled']) : null,
                    isset($_POST['push_notifications_present']) ? isset($_POST['push_notifications_enabled']) : null,
                    isset($_POST['beta_user_present']) ? isset($_POST['is_beta_user']) : null
                );
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Die Benutzerdaten wurden gespeichert.'];
                $this->redirect('/?page=users');

            case 'user-role':
                $actor = $this->requireRole(['admin']);
                $this->users->changeRole($this->positiveId($_POST['id'] ?? null), (string) ($_POST['role'] ?? ''), (int) $actor['id']);
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Die Rolle wurde geändert.'];
                $this->redirect('/?page=users');

            case 'user-deactivate':
                $actor = $this->requireRole(['admin']);
                $this->users->deactivate($this->positiveId($_POST['id'] ?? null), (int) $actor['id']);
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Das Konto wurde deaktiviert.'];
                $this->redirect('/?page=users');

            case 'user-delete':
                $actor = $this->requireRole(['admin']);
                $this->users->delete($this->positiveId($_POST['id'] ?? null), (int) $actor['id']);
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Der Benutzer wurde gelöscht. Zugehörige Reservierungen bleiben erhalten.'];
                $this->redirect('/?page=users');

            case 'resource-save':
                $this->requireRole(['admin']);
                $resourceId = trim((string) ($_POST['id'] ?? ''));
                $standardCabin = $_POST['is_standard_cabin'] ?? null;
                if ($standardCabin !== null && (!is_string($standardCabin) || !in_array($standardCabin, ['0', '1'], true))) {
                    throw new RuntimeException('Die Standard-Kennzeichnung ist ungültig.');
                }
                $this->resources->save(
                    (string) ($_POST['type'] ?? ''),
                    (string) ($_POST['name'] ?? ''),
                    $resourceId === '' ? null : $this->positiveId($resourceId),
                    $standardCabin === null ? null : $standardCabin === '1'
                );
                $_SESSION['_flash'] = [
                    'type' => 'success',
                    'message' => $resourceId === '' ? 'Die Ressource wurde angelegt.' : 'Die Ressource wurde geändert.',
                ];
                $this->redirect($this->resourceReturnUrl());

            case 'team-save':
                $this->requireRole(['admin', 'manager']);
                $teamId = trim((string) ($_POST['id'] ?? ''));
                $teamInput = [
                    'id' => $teamId,
                    'name' => is_string($_POST['name'] ?? null) ? $_POST['name'] : '',
                    'is_active' => ($_POST['is_active'] ?? '') === '1',
                    'spielplus_matches' => ($_POST['spielplus_matches'] ?? '') === '1',
                    'official_referee' => ($_POST['official_referee'] ?? '') === '1',
                    'user_ids' => is_array($_POST['user_ids'] ?? null)
                        ? array_values(array_filter($_POST['user_ids'], static fn($id): bool => is_string($id) && ctype_digit($id)))
                        : [],
                ];
                try {
                    $this->teams->save(
                        $teamId === '' ? null : $this->positiveId($teamId),
                        $teamInput['name'],
                        $teamInput['is_active'],
                        $this->postedIds('user_ids'),
                        $teamInput['spielplus_matches'],
                        $teamInput['official_referee']
                    );
                } catch (Throwable $exception) {
                    $_SESSION['_team_input'] = $teamInput;
                    throw $exception;
                }
                unset($_SESSION['_team_input']);
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Die Mannschaft wurde gespeichert.'];
                $this->redirect($teamId === '' && ($_POST['continue'] ?? '') === '1'
                    ? '/?page=teams&form=create'
                    : '/?page=teams');

            case 'team-users-save':
                $this->requireRole(['admin', 'manager']);
                $teamId = $this->positiveId($_POST['id'] ?? null);
                $teamInput = [
                    'id' => (string) $teamId,
                    'user_ids' => is_array($_POST['user_ids'] ?? null)
                        ? array_values(array_filter($_POST['user_ids'], static fn($id): bool => is_string($id) && ctype_digit($id)))
                        : [],
                ];
                try {
                    $this->teams->setTeamUsers($teamId, $this->postedIds('user_ids'));
                } catch (Throwable $exception) {
                    $_SESSION['_team_input'] = $teamInput;
                    throw $exception;
                }
                unset($_SESSION['_team_input']);
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Die Personenzuordnung wurde gespeichert.'];
                $this->redirect('/?page=teams');

            case 'teams-table-save':
                $this->requireRole(['admin', 'manager']);
                $postedTeams = $_POST['teams'] ?? null;
                $inlineInput = [];
                try {
                    if (!is_array($postedTeams) || $postedTeams === []) {
                        throw new RuntimeException('Es wurden keine Mannschaftsänderungen übermittelt.');
                    }
                    $teams = [];
                    foreach ($postedTeams as $key => $values) {
                        if (!is_array($values) || !is_string($values['name'] ?? null)
                            || !in_array($values['is_active'] ?? null, ['0', '1'], true)
                            || (isset($values['spielplus_matches']) && $values['spielplus_matches'] !== '1')
                            || (isset($values['official_referee']) && $values['official_referee'] !== '1')) {
                            throw new RuntimeException('Die Mannschaftsdaten sind ungültig.');
                        }
                        $inlineInput[$key] = [
                            'name' => $values['name'],
                            'is_active' => $values['is_active'],
                            'spielplus_matches' => isset($values['spielplus_matches']),
                            'official_referee' => isset($values['official_referee']),
                        ];
                        $teams[] = [
                            'id' => is_string($key) && preg_match('/^new-[0-9]+$/D', $key) ? null : $this->positiveId($key),
                            'name' => $inlineInput[$key]['name'],
                            'is_active' => $inlineInput[$key]['is_active'] === '1',
                            'spielplus_matches' => $inlineInput[$key]['spielplus_matches'],
                            'official_referee' => $inlineInput[$key]['official_referee'],
                        ];
                    }
                    $this->teams->saveTable($teams);
                } catch (Throwable $exception) {
                    $_SESSION['_team_inline_input'] = $inlineInput;
                    throw $exception;
                }
                unset($_SESSION['_team_inline_input']);
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Die Mannschaften wurden gespeichert.'];
                $this->redirect('/?page=teams');

            case 'team-delete':
                $this->requireRole(['admin', 'manager']);
                $this->teams->delete($this->positiveId($_POST['id'] ?? null));
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Die Mannschaft wurde gelöscht.'];
                $this->redirect('/?page=teams');

            case 'team-active':
                $this->requireRole(['admin', 'manager']);
                $active = $_POST['active'] ?? null;
                if (!is_string($active) || !in_array($active, ['0', '1'], true)) {
                    throw new RuntimeException('Der Mannschaftsstatus ist ungültig.');
                }
                $this->teams->setActive($this->positiveId($_POST['id'] ?? null), $active === '1');
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Der Mannschaftsstatus wurde geändert.'];
                $this->redirect('/?page=teams');

            case 'booking-type-save':
                $this->requireRole(['admin']);
                $code = trim((string) ($_POST['code'] ?? ''));
                $trainerRequestable = $_POST['trainer_requestable'] ?? '0';
                if (!is_string($trainerRequestable) || !in_array($trainerRequestable, ['0', '1'], true)) {
                    throw new RuntimeException('Die Trainerfreigabe ist ungültig.');
                }
                $this->bookingTypes->save(
                    (string) ($_POST['name'] ?? ''),
                    (string) ($_POST['color'] ?? ''),
                    $code === '' ? null : $code,
                    $trainerRequestable === '1'
                );
                $_SESSION['_flash'] = [
                    'type' => 'success',
                    'message' => $code === '' ? 'Die Buchungsart wurde angelegt.' : 'Die Buchungsart wurde gespeichert.',
                ];
                $this->redirect('/?page=booking-types');

            case 'booking-type-status':
                $this->requireRole(['admin']);
                $active = (string) ($_POST['active'] ?? '');
                if (!in_array($active, ['0', '1'], true)) {
                    throw new RuntimeException('Der Buchungsartenstatus ist ungültig.');
                }
                $this->bookingTypes->setActive(
                    (string) ($_POST['code'] ?? ''),
                    $active === '1'
                );
                $_SESSION['_flash'] = [
                    'type' => 'success',
                    'message' => $active === '1'
                        ? 'Die Buchungsart wurde aktiviert.'
                        : 'Die Buchungsart wurde archiviert.',
                ];
                $this->redirect('/?page=booking-types');

            case 'booking-type-remove':
                $this->requireRole(['admin']);
                $deleted = $this->bookingTypes->remove((string) ($_POST['code'] ?? ''));
                $_SESSION['_flash'] = [
                    'type' => 'success',
                    'message' => $deleted
                        ? 'Die Buchungsart wurde gelöscht.'
                        : 'Die Buchungsart wird für bestehende Termine archiviert.',
                ];
                $this->redirect('/?page=booking-types');

            case 'resource-active':
                $this->requireRole(['admin']);
                $active = (string) ($_POST['active'] ?? '');
                if (!in_array($active, ['0', '1'], true)) {
                    throw new RuntimeException('Der Ressourcenstatus ist ungültig.');
                }
                $this->resources->setActive($this->positiveId($_POST['id'] ?? null), $active === '1');
                $_SESSION['_flash'] = ['type' => 'success', 'message' => 'Der Ressourcenstatus wurde geändert.'];
                $this->redirect($this->resourceReturnUrl());

            case 'resource-delete':
                $this->requireRole(['admin']);
                $deletedBookings = $this->resources->delete($this->positiveId($_POST['id'] ?? null));
                $message = $deletedBookings === 0
                    ? 'Die Ressource wurde gelöscht. Es waren keine Buchungen verknüpft.'
                    : 'Die Ressource und ' . $deletedBookings . ' zugehörige '
                        . ($deletedBookings === 1 ? 'Buchung' : 'Buchungen')
                        . ' wurden gelöscht. Es wurden keine E-Mails versendet.';
                $_SESSION['_flash'] = [
                    'type' => 'success',
                    'message' => $message,
                ];
                $this->redirect($this->resourceReturnUrl());

            case 'booking-approve':
                $actor = $this->requireRole(['admin', 'manager']);
                $cabinIds = $_POST['cabin_ids'] ?? [];
                if (!is_array($cabinIds)) {
                    throw new RuntimeException('Die Kabinenauswahl ist ungültig.');
                }
                $result = $this->bookings->approve($this->postedAssignmentIds(), $actor, $cabinIds);
                $_SESSION['_flash'] = [
                    'type' => $result['mail_errors'] !== [] ? 'warning' : 'success',
                    'message' => 'Die Anfrage wurde freigegeben.'
                        . ($result['mail_errors'] !== [] ? ' Die Benachrichtigung konnte nicht vorgemerkt werden.' : ''),
                ];
                $this->redirect('/?page=dashboard');

            case 'booking-reject':
                $actor = $this->requireRole(['admin', 'manager']);
                $mailErrors = $this->bookings->reject(
                    $this->postedAssignmentIds(),
                    $actor,
                    (string) ($_POST['reason'] ?? '')
                );
                $_SESSION['_flash'] = [
                    'type' => $mailErrors !== [] ? 'warning' : 'success',
                    'message' => 'Die Anfrage wurde abgelehnt.'
                        . ($mailErrors !== [] ? ' Die Benachrichtigung konnte nicht vorgemerkt werden.' : ''),
                ];
                $this->redirect('/?page=dashboard');

            case 'booking-delete':
                $actor = $this->requireRole(['trainer']);
                $mailErrors = $this->bookings->deletePendingRequests($this->postedAssignmentIds(), $actor);
                $_SESSION['_flash'] = [
                    'type' => $mailErrors !== [] ? 'warning' : 'success',
                    'message' => 'Die offene Anfrage wurde gelöscht.'
                        . ($mailErrors !== [] ? ' Die Benachrichtigung konnte nicht vorgemerkt werden.' : ''),
                ];
                $this->redirect('/?page=dashboard');

            case 'request-edit':
                $actor = $this->requireRole(['admin', 'manager', 'trainer']);
                $result = $this->bookings->editPendingRequest(
                    $this->positiveId($_POST['occurrence_id'] ?? null),
                    $_POST,
                    $actor,
                    ($_POST['approve'] ?? '') === '1'
                );
                $message = $result['approved'] > 0
                    ? 'Die Anfrage wurde freigegeben.'
                    : 'Die Anfrage wurde geändert.';
                if ($result['mail_errors'] !== []) {
                    $message .= ' Die Benachrichtigung konnte nicht vorgemerkt werden.';
                }
                $_SESSION['_flash'] = [
                    'type' => $result['mail_errors'] !== [] ? 'warning' : 'success',
                    'message' => $message,
                ];
                $this->redirect('/?page=dashboard');

            case 'booking-delete-period':
                $actor = $this->requireRole(['admin', 'manager']);
                if (($_POST['confirmed'] ?? '') !== 'yes') {
                    throw new RuntimeException('Bitte bestätige die Löschung zweimal.');
                }
                $allDates = ($_POST['all_dates'] ?? '') === '1';
                $result = $this->bookings->deleteInPeriod(
                    (string) ($_POST['from'] ?? ''),
                    (string) ($_POST['until'] ?? ''),
                    (string) ($_POST['selection'] ?? ''),
                    $actor,
                    $allDates
                );
                $_SESSION['_flash'] = [
                    'type' => $result['mail_errors'] !== [] ? 'warning' : 'success',
                    'message' => ($result['affected'] === 0
                        ? ($allDates ? 'Es wurden keine Termine gefunden.' : 'Im gewählten Zeitraum wurden keine passenden Termine gefunden.')
                        : 'Die Löschung betrifft ' . $result['affected'] . ' Termin(e). '
                            . $result['assignments'] . ' Platz-/Fahrzeugzuordnung(en) wurden gelöscht. '
                            . 'Es wurden keine E-Mails versendet.')
                        . ($result['mail_errors'] !== [] ? ' Vorgemerkte Benachrichtigungen konnten nicht aktualisiert werden.' : ''),
                ];
                $this->redirect('/');

            case 'booking-cancel':
                $actor = $this->requireRole(['admin', 'manager']);
                $scope = (string) ($_POST['scope'] ?? 'one');
                $result = $this->bookings->cancel(
                    $this->positiveId($_POST['assignment_id'] ?? null),
                    $actor,
                    $scope,
                    ($_POST['spielplus_cancel'] ?? '') === '1'
                );
                $cancelledMessage = $result['cancelled'] === 1
                    ? 'Die Buchung wurde gelöscht.'
                    : $result['cancelled'] . ' Buchungen wurden gelöscht.';
                $_SESSION['_flash'] = [
                    'type' => $result['mail_errors'] !== [] ? 'warning' : 'success',
                    'message' => $cancelledMessage
                        . ($result['mail_errors'] !== [] ? ' Die Benachrichtigung konnte nicht vorgemerkt werden.' : ''),
                ];
                $this->redirect('/');

            case 'booking-own-text':
                $actor = $this->requireRole(['trainer']);
                $count = $this->bookings->editOwnText(
                    $this->positiveId($_POST['occurrence_id'] ?? null), $_POST, $actor
                );
                $_SESSION['_flash'] = [
                    'type' => 'success',
                    'message' => 'Die Texte für ' . $count . ' Termin(e) wurden gespeichert.',
                ];
                $this->redirect('/');

            case 'booking-own-cancel':
                $actor = $this->requireRole(['trainer']);
                $result = $this->bookings->cancelOwnBooking(
                    $this->positiveId($_POST['occurrence_id'] ?? null), $actor
                );
                $message = ($result['pending'] ?? false)
                    ? 'Die Stornierungsanfrage wurde an die Verwalter übermittelt.'
                    : 'Die Buchung wurde storniert.';
                if ($result['mail_errors'] !== []) {
                    $message .= ' Die Benachrichtigung konnte nicht vorgemerkt werden.';
                } elseif (!($result['pending'] ?? false)) {
                    $message .= ' Die Benachrichtigung der Verwalter wurde vorgemerkt.';
                }
                $_SESSION['_flash'] = [
                    'type' => $result['mail_errors'] !== [] ? 'warning' : 'success',
                    'message' => $message,
                ];
                $this->redirect('/');

            case 'booking-change-decision':
                $actor = $this->requireRole(['admin', 'manager']);
                $decision = (string) ($_POST['decision'] ?? '');
                if (!in_array($decision, ['approve', 'reject'], true)) {
                    throw new RuntimeException('Die Entscheidung ist ungültig.');
                }
                $result = $this->bookings->decideConfirmedChange(
                    $this->positiveId($_POST['request_id'] ?? null),
                    $actor, $decision === 'approve', (string) ($_POST['reason'] ?? ''),
                    (string) ($_POST['version'] ?? ''),
                    ($_POST['spielplus_create'] ?? '') === '1',
                    ($_POST['official_referee'] ?? '') === '1',
                    ($_POST['spielplus_cancel'] ?? '') === '1'
                );
                $_SESSION['_flash'] = [
                    'type' => $result['mail_errors'] !== [] ? 'warning' : 'success',
                    'message' => $decision === 'approve' ? 'Die Anfrage wurde freigegeben.' : 'Die Anfrage wurde abgelehnt.',
                ];
                if ($result['mail_errors'] !== []) {
                    $_SESSION['_flash']['message'] .= ' Die Benachrichtigung konnte nicht vorgemerkt werden.';
                }
                $this->redirect('/?page=dashboard');

            case 'booking-change-delete':
                $actor = $this->requireRole(['trainer']);
                $this->bookings->deleteOwnChangeRequest(
                    $this->positiveId($_POST['request_id'] ?? null),
                    (string) ($_POST['version'] ?? ''),
                    $actor
                );
                $_SESSION['_flash'] = [
                    'type' => 'success',
                    'message' => 'Die Änderungsanfrage wurde gelöscht.',
                ];
                $this->redirect('/?page=dashboard');

            case 'booking-cabin-cancel':
                $actor = $this->requireRole(['admin', 'manager']);
                $result = $this->bookings->cancelCabin(
                    $this->positiveId($_POST['occurrence_id'] ?? null),
                    $this->positiveId($_POST['cabin_id'] ?? null),
                    $actor,
                    (string) ($_POST['scope'] ?? 'one')
                );
                $_SESSION['_flash'] = [
                    'type' => $result['mail_errors'] !== [] ? 'warning' : 'success',
                    'message' => 'Die Kabinenbelegung wurde gelöscht.'
                        . ($result['mail_errors'] !== [] ? ' Die Benachrichtigung konnte nicht vorgemerkt werden.' : ''),
                ];
                $this->redirect('/');

            case 'booking-notifications-send':
                $this->requireRole(['admin', 'manager']);
                // Versand zu Ende führen, ohne währenddessen andere Requests der Sitzung zu blockieren.
                ignore_user_abort(true);
                if (function_exists('set_time_limit')) {
                    set_time_limit(300);
                }
                session_write_close();
                try {
                    $bookingResult = $this->notifications->sendNow();
                    $spielplusResult = $this->spielplusNotifications->sendNow();
                    $result = [
                        'sent_recipients' => $bookingResult['sent_recipients']
                            + $spielplusResult['sent_recipients'],
                        'sent_notifications' => $bookingResult['sent_notifications']
                            + $spielplusResult['sent_notifications'],
                        'errors' => array_merge($bookingResult['errors'], $spielplusResult['errors']),
                    ];
                } finally {
                    session_start();
                }
                $sent = $result['sent_recipients'];
                $_SESSION['_flash'] = $result['errors'] !== []
                    ? [
                        'type' => 'warning',
                        'message' => "{$sent} E-Mail(s) versendet. Dabei sind Fehler aufgetreten; "
                            . 'nicht versendete Nachrichten werden automatisch erneut versucht.',
                    ]
                    : [
                        'type' => $sent === 0 ? 'info' : 'success',
                        'message' => $sent === 0
                            ? 'Es waren keine E-Mails zu versenden.'
                            : "{$sent} E-Mail(s) versendet.",
                    ];
                $this->redirect('/?page=booking-mails');

            default:
                http_response_code(404);
                echo 'Aktion nicht gefunden.';
        }
    }

    private function pendingMailCount(): int
    {
        return $this->notifications->pendingMailCount()
            + $this->spielplusNotifications->pendingMailCount();
    }

    private function renderPage(string $page): void
    {
        $databaseStatus = $this->databaseSetup->status();
        $user = $databaseStatus['schema_complete'] ? $this->auth->currentUser() : null;
        $this->csrf = Security::csrfToken();
        $flash = $_SESSION['_flash'] ?? null;
        unset($_SESSION['_flash']);
        $content = '';
        $clientData = [];

        switch ($page) {
            case 'booking-mails':
                $this->requireRole(['admin', 'manager']);
                $mailPage = filter_var($_GET['mail_page'] ?? 1, FILTER_VALIDATE_INT);
                $bookingQueue = array_map(
                    static fn(array $mail): array => $mail + ['source' => 'Buchung'],
                    $this->notifications->queuedMailOverview()
                );
                $spielplusQueue = array_map(
                    static fn(array $mail): array => $mail + ['source' => 'SpielPlus'],
                    $this->spielplusNotifications->queuedMailOverview()
                );
                $bookingHistoryCount = $this->notifications->deliveryHistory(1, 1)['total'];
                $spielplusHistoryCount = $this->spielplusNotifications->deliveryHistory(1, 1)['total'];
                $mailCount = count($bookingQueue) + count($spielplusQueue)
                    + $bookingHistoryCount + $spielplusHistoryCount;
                $mailPageCount = max(1, (int) ceil($mailCount / 25));
                $mailPage = $mailPage === false ? 1 : max(1, min($mailPage, $mailPageCount));
                $historyLimit = $mailPage * 25;
                $bookingHistory = $this->notifications->deliveryHistory(1, $historyLimit);
                $bookingHistory['items'] = array_map(
                    static fn(array $mail): array => $mail + ['source' => 'Buchung'],
                    $bookingHistory['items']
                );
                $spielplusHistory = $this->spielplusNotifications->deliveryHistory(1, $historyLimit);
                $content = Views::bookingMails(
                    $bookingQueue,
                    $bookingHistory,
                    $mailPage,
                    $this->pendingMailCount(),
                    $this->csrf,
                    $spielplusQueue,
                    $spielplusHistory
                );
                break;

            case 'calendar':
            case 'dashboard':
                if ($page === 'dashboard') {
                    $user = $this->requireRole(['admin', 'manager', 'trainer']);
                }
                $resources = $this->resources->all();
                $bookingTypes = $this->bookingTypes->all();
                $includeClosedRequests = ($_GET['requests'] ?? '') === 'all';
                $requestPage = filter_var($_GET['requests_page'] ?? 1, FILTER_VALIDATE_INT);
                $requestPage = $requestPage === false || $requestPage < 1 ? 1 : $requestPage;
                $focusRequest = filter_var($_GET['request_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $requestListing = $user !== null && in_array($user['role'], ['admin', 'manager', 'trainer'], true)
                    ? $this->bookings->requests(
                        $user, $includeClosedRequests, $requestPage, 10, $focusRequest === false ? null : $focusRequest
                    )
                    : ['items' => [], 'total' => 0, 'page' => 1, 'page_count' => 1, 'page_size' => 10];
                $assignedTeams = $user !== null
                    ? $this->teams->forUser((int) $user['id'])
                    : [];
                $dashboardView = $assignedTeams !== [] && ($_GET['dashboard_view'] ?? '') === 'teams'
                    ? 'teams'
                    : 'requests';
                $teamPage = filter_var($_GET['team_page'] ?? 1, FILTER_VALIDATE_INT);
                $teamPage = $teamPage === false || $teamPage < 1 ? 1 : $teamPage;
                $teamListing = $dashboardView === 'teams'
                    ? $this->bookings->teamAppointments($user, $teamPage, 10)
                    : ['items' => [], 'total' => 0, 'page' => 1, 'page_count' => 1, 'page_size' => 10];
                $requestBaseUrl = $page === 'dashboard' ? '/?page=dashboard' : '/';
                $content = Views::calendar(
                    $user,
                    $this->csrf,
                    $resources,
                    $requestListing['items'],
                    $includeClosedRequests,
                    $requestListing['page'],
                    $requestListing['total'],
                    $requestListing['page_count'],
                    $requestListing['page_size'],
                    $requestBaseUrl,
                    $bookingTypes,
                    $user !== null ? $this->bookings->changeRequests($user, $includeClosedRequests) : [],
                    $assignedTeams,
                    $teamListing['items'],
                    $teamListing['page'],
                    $teamListing['total'],
                    $teamListing['page_count'],
                    $teamListing['page_size'],
                    $dashboardView
                );
                $clientData = [
                    'showAllRequests' => $includeClosedRequests,
                    'bookingTypes' => $bookingTypes,
                    'bookingSettings' => (new FunctionalSettings($this->pdo))->get('booking'),
                    'bookingDurations' => (new FunctionalSettings($this->pdo))->bookingDurations(),
                    'calendarSettings' => (new FunctionalSettings($this->pdo))->get('calendar'),
                    'resources' => array_values(array_map(
                        static fn(array $resource): array => [
                            'id' => (int) $resource['id'],
                            'type' => $resource['type'],
                            'name' => $resource['name'],
                        ],
                        array_filter($resources, static fn(array $resource): bool => in_array($resource['type'], ['pitch', 'bus', 'cabin'], true))
                    )),
                ];
                if (!$this->initialAdminExists()) {
                    $content = '<div class="alert alert-info">Das System ist noch nicht eingerichtet. <a href="/?page=setup">Ersten Administrator einrichten</a></div>' . $content;
                }
                break;

            case 'login':
                $content = Views::login($this->csrf);
                break;

            case 'register':
                if ($user !== null) {
                    throw new RuntimeException('Bitte melde dich vor der Registrierung ab.');
                }
                $input = $_SESSION['_registration_input'] ?? [];
                unset($_SESSION['_registration_input']);
                $suggestions = $this->users->registrationUsernameSuggestions((string) ($input['username'] ?? ''));
                $content = Views::register($this->csrf, $input, $suggestions, $this->teams->all());
                break;

            case 'registrations':
                $user = $this->requireRole(['admin', 'manager']);
                $content = Views::registrations($this->users->registrations(), $this->csrf, $user['role']);
                break;

            case 'setup':
                $adminExists = $this->initialAdminExists();
                if ($databaseStatus['schema_complete'] && $adminExists) {
                    http_response_code(404);
                    $content = '<section class="panel-card p-4"><h1 class="h3">Setup abgeschlossen</h1><p>Der Einrichtungsassistent ist bereits gesperrt.</p></section>';
                } else {
                    $content = Views::setup($this->csrf, '', $databaseStatus, !$adminExists);
                }
                break;

            case 'invite':
                $content = Views::invite((string) ($_GET['token'] ?? ''), $this->csrf);
                break;

            case 'forgot':
                $content = Views::forgot($this->csrf);
                break;

            case 'reset':
                $content = Views::reset((string) ($_GET['token'] ?? ''), $this->csrf);
                break;

            case 'users':
                $user = $this->requireRole(['admin']);
                $content = Views::users(
                    $this->users->all(),
                    $this->csrf,
                    (int) $user['id'],
                    is_array($flash) && ($flash['type'] ?? '') === 'danger'
                        && in_array((string) ($_GET['form'] ?? ''), ['invite', 'create'], true)
                        ? (string) ($flash['message'] ?? '') : '',
                    (string) ($_GET['form'] ?? ''),
                    $this->teams->all(true)
                );
                break;

            case 'profile':
                $this->requireUser();
                $this->redirect('/?edit-profile=1');

            case 'spielplus':
                $user = $this->requireRole(['admin', 'manager']);
                $importer = new SpielplusImport($this->pdo, $this->bookings);
                $rows = $importer->classify($_SESSION['_spielplus_rows'] ?? []);
                if (isset($_SESSION['_spielplus_rows'])) {
                    $_SESSION['_spielplus_rows'] = $rows;
                }
                $mapping = $importer->mappings($rows);
                $postedMapping = $_SESSION['_spielplus_mapping'] ?? [];
                foreach ($mapping as $key => &$team) {
                    if (isset($_SESSION['_spielplus_mapping'])) {
                        $value = $postedMapping[$key] ?? [];
                        $team['ids'] = is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
                    }
                }
                unset($team);
                $content = Views::spielplusImport(
                    $this->csrf, $rows, $mapping, $this->resources->all(), $_SESSION['_spielplus_selection'] ?? null,
                    $_SESSION['_spielplus_filename'] ?? null, $this->teams->all()
                );
                break;

            case 'resources':
                $this->requireRole(['admin']);
                $category = (string) ($_GET['category'] ?? '');
                if ($category !== '' && !in_array($category, ['pitch', 'bus', 'cabin'], true)) {
                    http_response_code(404);
                    $content = '<section class="panel-card p-4"><h1 class="h3">Seite nicht gefunden</h1></section>';
                    break;

                }
                $content = Views::resources(
                    $this->resources->all(true),
                    $this->resources->categories(),
                    $this->csrf,
                    '',
                    (string) ($_GET['form'] ?? ''),
                    $category
                );
                break;

            case 'teams':
                $this->requireRole(['admin', 'manager']);
                $teamInput = $_SESSION['_team_input'] ?? [];
                $teamInlineInput = $_SESSION['_team_inline_input'] ?? [];
                unset($_SESSION['_team_input'], $_SESSION['_team_inline_input']);
                $content = Views::teams(
                    $this->teams->managementOverview(),
                    $this->teams->users(),
                    $this->teams->assignments(),
                    $this->csrf,
                    (string) ($_GET['form'] ?? ''),
                    is_array($teamInput) ? $teamInput : [],
                    is_array($teamInput) && $teamInput !== [] && is_array($flash) && ($flash['type'] ?? '') === 'danger'
                        ? (string) ($flash['message'] ?? '') : '',
                    is_array($teamInlineInput) ? $teamInlineInput : []
                );
                break;

            case 'booking-types':
                $this->requireRole(['admin']);
                $content = Views::bookingTypes($this->bookingTypes->all(), $this->csrf);
                break;

            case 'database-migrations':
                $this->requireRole(['admin']);
                $this->redirect('/?page=system-settings');

            case 'system-settings':
                $this->requireRole(['admin']);
                $settingsInput = $_SESSION['_system_settings_input'] ?? [];
                unset($_SESSION['_system_settings_input']);
                $content = Views::settingsLayout('system', Views::systemSettings(
                    $this->config,
                    $this->databaseSetup->migrationStatus(),
                    $this->csrf,
                    is_array($settingsInput) ? $settingsInput : []
                ));
                break;

            case 'functional-settings':
                $this->requireRole(['admin']);
                $group = (string) ($_GET['group'] ?? 'booking');
                $values = (new FunctionalSettings($this->pdo))->get($group === 'spielplus' ? 'booking' : $group);
                $input = $_SESSION['_functional_settings_input'] ?? [];
                unset($_SESSION['_functional_settings_input']);
                if (is_array($input) && ($input['group'] ?? '') === $group) {
                    $values = array_replace($values, array_filter(
                        array_intersect_key($input, $values),
                        static fn($value): bool => is_string($value)
                    ));
                }
                $functionalSettings = new FunctionalSettings($this->pdo);
                $durations = $group === 'booking' ? $functionalSettings->bookingDurations() : [];
                if (($input['group'] ?? '') === $group && is_array($input['durations'] ?? null)) {
                    $durations = array_replace($durations, array_filter(
                        $input['durations'], static fn($value): bool => is_string($value)
                    ));
                }
                $content = Views::settingsLayout($group, Views::functionalSettings(
                    $group, $values, $this->csrf,
                    $group === 'booking' ? $functionalSettings->customBookingTypes() : [], $durations
                ));
                break;

            default:
                http_response_code(404);
                $content = '<section class="panel-card p-4"><h1 class="h3">Seite nicht gefunden</h1></section>';
        }

        echo Views::layout(
            $this->pageTitle($page),
            $content,
            $user,
            $this->csrf,
            $this->config->get('APP_URL'),
            is_array($flash) ? $flash : null,
            $clientData
        );
    }

    private function setupCompletionFlash(string $message): array
    {
        if ((string) ($_POST['seed_example_bookings'] ?? '') !== '1') {
            return ['type' => 'success', 'message' => $message];
        }
        try {
            $summary = $this->databaseSetup->seedExampleBookings();
            return [
                'type' => 'info',
                'message' => $message . ' Beispieldaten importiert: ' . $summary['inserted_bookings'] . ' Buchungen.',
            ];
        } catch (PDOException $exception) {
            error_log('Example booking setup failed: ' . $exception->getMessage());
            return [
                'type' => 'danger',
                'message' => $message . ' Die Beispieldaten konnten nicht importiert werden. '
                    . 'Prüfe die Stored-Procedure-Berechtigungen; technische Details stehen im Serverprotokoll.',
            ];
        } catch (RuntimeException $exception) {
            error_log('Example booking setup failed: ' . $exception->getMessage());
            return [
                'type' => 'danger',
                'message' => $message . ' Die Beispieldaten konnten nicht importiert werden: ' . $exception->getMessage(),
            ];
        }
    }

    private function initialAdminExists(): bool
    {
        if ($this->databaseSetup->hasTable('users')) {
            $adminCount = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM users WHERE role = 'admin'"
            )->fetchColumn();
            if ($adminCount > 0) {
                return true;
            }
        }

        if (!$this->databaseSetup->hasTable('app_settings')) {
            return false;
        }
        $statement = $this->pdo->query(
            "SELECT setting_value FROM app_settings WHERE setting_key = 'initial_admin_created'"
        );
        return $statement->fetchColumn() === '1';
    }

    /** @return array{0: string, 1: ?array} Redirect target and optional warning. */
    private function bookingTarget(?int $occurrenceId, array $user): array
    {
        $target = '/?page=dashboard';
        if ($occurrenceId === null) {
            return [$target, null];
        }
        $booking = $this->bookings->bookingLinkDetails($occurrenceId, $user);
        if ($booking === null) {
            return [$target, ['type' => 'warning', 'message' => 'Der verlinkte Termin ist nicht mehr verfügbar.']];
        }
        if ($booking['is_request']) {
            $includeClosed = $booking['status'] !== 'pending';
            $requestPage = $this->bookings->requestPageForOccurrence($occurrenceId, $user, $includeClosed);
            if ($includeClosed) {
                $target .= '&requests=all';
            }
            if ($requestPage !== null) {
                $target .= '&requests_page=' . $requestPage;
            }
        }
        return [$target . '&request_id=' . $occurrenceId, null];
    }

    private function loginDestination(array $query): ?array
    {
        $allowedParameters = [
            'booking-open' => ['request_id'],
            'booking-mails' => ['mail_page', 'queued_page', 'spielplus_mail_page'],
            'dashboard' => ['requests', 'requests_page', 'request_id'],
            'registrations' => [],
            'users' => ['form'],
            'profile' => [],
            'spielplus' => [],
            'resources' => ['category', 'form'],
            'teams' => ['form'],
            'booking-types' => [],
            'database-migrations' => [],
            'system-settings' => [],
            'functional-settings' => ['group'],
        ];
        $page = $query['page'] ?? null;
        if (!is_string($page) || !array_key_exists($page, $allowedParameters)) {
            return null;
        }

        $destination = ['page' => $page];
        foreach ($allowedParameters[$page] as $key) {
            $value = $query[$key] ?? null;
            if (is_string($value) && strlen($value) <= 120) {
                $destination[$key] = $value;
            }
        }
        return $destination;
    }

    private function requireUser(): array
    {
        $user = $this->auth->currentUser();
        if ($user === null) {
            throw new RuntimeException('Bitte melde dich an.');
        }

        return $user;
    }

    private function requireRole(array $roles): array
    {
        $user = $this->requireUser();
        if (!in_array($user['role'], $roles, true)) {
            throw new RuntimeException('Für diese Funktion fehlen die Rechte.');
        }

        return $user;
    }

    private function postedIds(string $key): array
    {
        $ids = $_POST[$key] ?? [];
        if (!is_array($ids)) {
            throw new RuntimeException('Die Zuordnung ist ungültig.');
        }
        return $ids;
    }

    private function positiveId(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new RuntimeException('Eine angegebene ID ist ungültig.');
        }

        return $id;
    }

    private function postedAssignmentIds(): array
    {
        if (($_POST['request_scope'] ?? '') === 'series') {
            $actor = $this->requireRole(['admin', 'manager', 'trainer']);
            return $this->bookings->pendingSeriesAssignmentIds(
                $this->positiveId($_POST['occurrence_id'] ?? null), $actor
            );
        }
        $values = $_POST['assignment_ids'] ?? [];
        if (!is_array($values)) {
            throw new RuntimeException('Die Auswahl der Buchungsplätze ist ungültig.');
        }
        if ($values === [] && isset($_POST['assignment_id'])) {
            $values[] = $_POST['assignment_id'];
        }

        return array_values(array_unique(array_map(
            fn(mixed $value): int => $this->positiveId($value),
            $values
        )));
    }

    private function jsonError(Throwable $exception): void
    {
        if ($exception instanceof RuntimeException || $exception instanceof \InvalidArgumentException) {
            http_response_code(400);
            $message = $exception->getMessage();
        } else {
            error_log('API request failed: ' . $exception->getMessage());
            http_response_code(500);
            $message = 'Die Anfrage konnte nicht verarbeitet werden.';
        }
        echo json_encode(['error' => $message], JSON_THROW_ON_ERROR);
    }

    private function resourceReturnUrl(): string
    {
        $category = $_POST['return_category'] ?? '';
        return is_string($category) && in_array($category, ['pitch', 'bus', 'cabin'], true)
            ? '/?page=resources&category=' . $category
            : '/?page=resources';
    }

    private function pageTitle(string $page): string
    {
        return match ($page) {
            'login' => 'Anmelden',
            'register' => 'Registrieren',
            'registrations' => 'Registrierungen',
            'setup' => 'Ersteinrichtung',
            'invite' => 'Konto einrichten',
            'forgot', 'reset' => 'Passwort',
            'profile' => 'Mein Profil',
            'dashboard' => 'Belegungsplan',
            'booking-mails' => 'Mailversand',
            'users' => 'Benutzerverwaltung',
            'resources' => 'Ressourcen',
            'teams' => 'Mannschaften',
            'booking-types' => 'Buchungsarten',
            'database-migrations', 'system-settings' => 'Systemeinstellungen',
            'functional-settings' => 'Einstellungen',
            'spielplus' => 'SpielPlus-Import',
            default => 'Belegungsplan',
        };
    }

    private function redirect(string $location): never
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
            && in_array((string) ($_GET['action'] ?? ''), [
                'booking-approve', 'request-edit', 'booking-reject', 'booking-delete',
                'booking-own-cancel', 'booking-change-decision', 'booking-cancel', 'booking-cabin-cancel',
            ], true)
            && isset($_SESSION['_flash'])) {
            $_SESSION['_flash']['show_inline'] = true;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
            && in_array((string) ($_GET['action'] ?? ''), [
                'register', 'registration-approve', 'registration-reject', 'password-request',
                'user-invite',
            ], true)
            && isset($_SESSION['_flash'])
            && in_array($_SESSION['_flash']['type'] ?? '', ['success', 'info'], true)) {
            $_SESSION['_flash']['mail_success'] = true;
        }
        header('Location: ' . $location, true, 303);
        exit;
    }
}
