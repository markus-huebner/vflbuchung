<?php
declare(strict_types=1);

use App\BookingService;
use App\BookingTypeService;
use App\Config;
use App\Database;
use App\Mailer;
use App\Recurrence;

require getcwd() . '/www/vendor/autoload.php';

$config = Config::fromEnvironment('/dev/null', '/dev/null');
if (!preg_match('/^vflbuchung_test_[a-z0-9]+$/', $config->get('DB_NAME'))) {
    throw new RuntimeException('Run this test only against a dedicated vflbuchung_test_* database with install.sql applied.');
}
$pdo = Database::connect($config);
$service = new BookingService($pdo, new Mailer($config), $config);
$pdo->exec('DROP TABLE booking_change_requests');
$setup = new App\DatabaseSetup($pdo);
$setup->applyLegacySchemaMigration();
$setup->applyLegacySchemaMigration();
if (!$setup->hasTable('booking_change_requests') || !$setup->status()['schema_complete']) {
    throw new RuntimeException('Existing installations must gain the change request table idempotently.');
}
foreach (['admin', 'manager', 'trainer'] as $role) {
    $pdo->prepare("INSERT INTO users (username, name, role, status) VALUES (:role, :name, :role_value, 'active')")
        ->execute(['role' => $role, 'name' => $role, 'role_value' => $role]);
    $actors[$role] = ['id' => (int) $pdo->lastInsertId(), 'role' => $role];
}
$admin = $actors['admin'];
$manager = $actors['manager'];
foreach (['pitch' => 4, 'cabin' => 2, 'bus' => 2] as $type => $count) {
    for ($index = 0; $index < $count; $index++) {
        $pdo->prepare(
            'INSERT INTO resources (category_id, name)
             SELECT id, :name FROM resource_categories WHERE code = :type'
        )->execute(['name' => $type . $index, 'type' => $type]);
        $resources[$type][] = (int) $pdo->lastInsertId();
    }
}

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function fails(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (RuntimeException|InvalidArgumentException $exception) {
        check(str_contains($exception->getMessage(), $message), 'Unexpected error: ' . $exception->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $message);
}

function createBooking(string $date, array $changes = [], ?array $actor = null): array
{
    global $service, $admin, $resources, $pdo;
    $data = array_replace([
        'event_type' => 'training', 'resource_mode' => 'pitch', 'resource_ids' => [$resources['pitch'][0]],
        'title' => 'Original title', 'private_notes' => 'Original note',
        'starts_at' => $date . 'T10:00', 'ends_at' => $date . 'T11:30', 'frequency' => 'none',
    ], $changes);
    $bookingActor = $actor ?? $admin;
    $result = $service->create($data, $bookingActor);
    $query = $pdo->prepare('SELECT id FROM booking_occurrences WHERE group_id = :id ORDER BY occurrence_no');
    $query->execute(['id' => $result['group_id']]);
    $occurrenceIds = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
    check(
        $occurrenceIds !== [] && $result['occurrence_id'] === $occurrenceIds[0],
        'Return the first created occurrence ID for post-create calendar selection.'
    );
    $requestCutoff = (new DateTimeImmutable('now'))->modify('-3 months')->format('Y-m-d');
    if ($bookingActor['role'] === 'trainer' && $date >= $requestCutoff) {
        $requestPage = $service->requestPageForOccurrence($result['occurrence_id'], $bookingActor);
        check($requestPage !== null, 'Find the page containing a newly created visible request.');
        $requestListing = $service->requests($bookingActor, false, $requestPage);
        $listedOccurrenceIds = array_map('intval', array_column($requestListing['items'], 'occurrence_id'));
        check(
            in_array($result['occurrence_id'], $listedOccurrenceIds, true),
            'The calculated request page must include the new occurrence.'
        );
    }
    return $occurrenceIds;
}

function editData(int $id, array $changes = [], string $scope = 'one'): array
{
    global $service, $admin;
    $details = $service->editableOccurrence($id, $admin);
    $rule = $details['recurrence_rule'] ?? ['frequency' => 'none'];
    if (($rule['limit_type'] ?? '') === 'count') $rule['count'] = $details['scope_counts'][$scope];
    return array_replace($details, $rule, [
        'starts_at' => (new DateTimeImmutable($details['start']))->format('Y-m-d\TH:i'),
        'ends_at' => (new DateTimeImmutable($details['end']))->format('Y-m-d\TH:i'),
        // The booking form submits HH:MM, the stored value includes seconds.
        'game_start_time' => substr((string) $details['game_start_time'], 0, 5),
        'scope' => $scope,
    ], $changes);
}

$requestEditData = function (int $id, array $actor, array $changes = [], string $scope = 'one') use ($service): array {
    $details = $service->editablePendingRequest($id, $actor, $scope === 'one' ? 'one' : 'all');
    $rule = $details['recurrence_rule'] ?? ['frequency' => 'none'];
    if (($rule['limit_type'] ?? '') === 'count') $rule['count'] = $details['scope_counts'][$scope];
    return array_replace($details, $rule, [
        'starts_at' => (new DateTimeImmutable($details['start']))->format('Y-m-d\TH:i'),
        'ends_at' => (new DateTimeImmutable($details['end']))->format('Y-m-d\TH:i'),
        'game_start_time' => substr((string) $details['game_start_time'], 0, 5),
        'scope' => $scope,
    ], $changes);
};

$seriesStart = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))
    ->modify('-4 months')->format('Y-m-d');
$seriesToReview = createBooking($seriesStart, [
    'resource_ids' => [$resources['pitch'][0], $resources['pitch'][1]],
    'frequency' => 'monthly', 'limit_type' => 'count', 'count' => 6,
], $actors['trainer']);
$allPending = $service->pendingSeriesAssignmentIds($seriesToReview[0], $manager);
check(count($allPending) === 12, 'Series actions include old and recent pending assignments.');
$service->approve([$allPending[0]], $manager);
$service->reject([$allPending[2]], $manager, 'Test');
$original = $pdo->prepare(
    'SELECT o.title, o.starts_at, a.status FROM booking_occurrences o
     JOIN booking_resource_assignments a ON a.occurrence_id = o.id WHERE a.id = ?'
);
$original->execute([$allPending[0]]);
$confirmedBefore = $original->fetch();
$original->execute([$allPending[2]]);
$rejectedBefore = $original->fetch();
foreach ([$manager, $actors['trainer']] as $viewer) {
    $rows = array_values(array_filter(
        $service->requests($viewer, true, 1, 50)['items'],
        static fn(array $row): bool => in_array((string) $seriesToReview[0], explode(',', $row['occurrence_ids']), true)
    ));
    check(count($rows) === 1 && (int) $rows[0]['is_series_summary'] === 1
        && (int) $rows[0]['occurrence_count'] === 6 && $rows[0]['assignment_status'] === 'pending',
        'Partially decided series must appear as a single pending series for both roles.');
}
$change = $requestEditData($seriesToReview[0], $manager, ['title' => 'Series changed'], 'all');
$changed = $service->editPendingRequest($seriesToReview[0], $change, $manager, true);
check($changed['approved'] === 10, 'Approval must cover all updated pending series assignments.');
$original->execute([$allPending[0]]);
check($original->fetch() === $confirmedBefore, 'Editing a series must preserve confirmed assignments and their occurrence.');
$original->execute([$allPending[2]]);
check($original->fetch() === $rejectedBefore, 'Editing a series must preserve rejected assignments and their occurrence.');

$seriesToReject = createBooking('2034-01-01', [
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 3,
], $actors['trainer']);
$rejectionIds = $service->pendingSeriesAssignmentIds($seriesToReject[1], $manager);
$service->approve([$rejectionIds[0]], $manager);
$service->reject($service->pendingSeriesAssignmentIds($seriesToReject[1], $manager), $manager, 'Test');
$original->execute([$rejectionIds[0]]);
check($original->fetch()['status'] === 'confirmed', 'Series rejection must preserve confirmed assignments.');
foreach (array_slice($rejectionIds, 1) as $id) {
    $original->execute([$id]);
    check($original->fetch()['status'] === 'rejected', 'Series rejection must reject all remaining requests.');
}

$seriesToDelete = createBooking('2034-02-01', [
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 3,
], $actors['trainer']);
$deletionIds = $service->pendingSeriesAssignmentIds($seriesToDelete[0], $actors['trainer']);
$service->approve([$deletionIds[0]], $manager);
$service->deletePendingRequests($service->pendingSeriesAssignmentIds($seriesToDelete[1], $actors['trainer']), $actors['trainer']);
$original->execute([$deletionIds[0]]);
check($original->fetch()['status'] === 'confirmed', 'Series withdrawal must preserve confirmed assignments.');
$original->execute([$deletionIds[1]]);
check($original->fetch() === false, 'Series withdrawal must remove pending assignments.');

$seriesToReschedule = createBooking('2034-03-01', [
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 3,
], $actors['trainer']);
$rescheduleIds = $service->pendingSeriesAssignmentIds($seriesToReschedule[0], $manager);
$service->approve([$rescheduleIds[0]], $manager);
$original->execute([$rescheduleIds[0]]);
$beforeReschedule = $original->fetch();
$pendingPreview = $requestEditData($seriesToReschedule[1], $actors['trainer'], ['count' => 4], 'all');
$pendingPreview['mode'] = 'request-edit';
check($service->previewRecurrence($pendingPreview, $actors['trainer']) === '2034-03-05',
    'Request previews must calculate the remaining pending series and ignore decided occurrences.');
$service->editPendingRequest($seriesToReschedule[1], $requestEditData(
    $seriesToReschedule[1], $actors['trainer'], ['count' => 4], 'all'
), $actors['trainer']);
$original->execute([$rescheduleIds[0]]);
check($original->fetch() === $beforeReschedule, 'Changing the recurrence must preserve decided occurrences.');
check(count($service->pendingSeriesAssignmentIds($seriesToReschedule[1], $actors['trainer'])) === 4,
    'Changing recurrence must regenerate the open part of the series.');
$pendingEnd = $pdo->prepare(
    "SELECT MAX(starts_at) FROM booking_occurrences WHERE group_id = (SELECT group_id FROM booking_occurrences WHERE id = ?)
     AND status = 'pending'"
);
$pendingEnd->execute([$seriesToReschedule[1]]);
check(Recurrence::fromDatabase($pendingEnd->fetchColumn())->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d')
    === '2034-03-05', 'The saved request must match the preview.');

$seriesToReduce = createBooking('2034-04-01', [
    'resource_ids' => [$resources['pitch'][0], $resources['pitch'][1]],
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 2,
], $actors['trainer']);
$reductionIds = $service->pendingSeriesAssignmentIds($seriesToReduce[0], $manager);
$service->approve([$reductionIds[0]], $manager);
$result = $service->editPendingRequest($seriesToReduce[0], $requestEditData(
    $seriesToReduce[0], $manager, ['resource_ids' => [$resources['pitch'][0]]], 'all'
), $manager, true);
check($result['approved'] === 1, 'Removing a resource must not recreate decided assignments or leave empty requests.');
$original->execute([$reductionIds[0]]);
check($original->fetch()['status'] === 'confirmed', 'Removing a pending resource must preserve confirmed assignments.');

$bookingTypeService = new BookingTypeService($pdo);
$restrictedTypeCode = $bookingTypeService->save('Nur für Admins', 'red', null, false);
fails(
    fn() => createBooking('2031-02-01', ['event_type' => $restrictedTypeCode], $actors['trainer']),
    'Buchungsart keine Anfragen'
);

$pendingRequestId = createBooking('2031-03-01', [
    'resource_ids' => [$resources['pitch'][0], $resources['pitch'][1]],
], $actors['trainer'])[0];
$pendingRequestEvents = array_values(array_filter(
    $service->events('2031-03-01', '2031-03-02', 'pitch', false),
    static fn(array $event): bool => (int) $event['occurrence_id'] === $pendingRequestId
));
check(count($pendingRequestEvents) === 2, 'Create a multi-place pending request for the shared edit flow.');
$groupedTrainerRequests = array_values(array_filter(
    $service->requests($actors['trainer'])['items'],
    static fn(array $request): bool => (int) $request['occurrence_id'] === $pendingRequestId
));
check(
    count($groupedTrainerRequests) === 1
        && count(explode(',', $groupedTrainerRequests[0]['pending_assignment_ids'])) === 2
        && count(explode(',', $groupedTrainerRequests[0]['resource_ids'])) === 2,
    'A multi-place request must be shown once with all pending assignment IDs.'
);
$today = new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
$submittedFirst = createBooking($today->modify('+2 months')->format('Y-m-d'), [], $actors['trainer'])[0];
$submittedSecond = createBooking($today->modify('+1 month')->format('Y-m-d'), [], $actors['trainer'])[0];
$submissionOrder = $service->requests($actors['trainer'], false, 1, 50);
$submissionOrderIds = array_map('intval', array_column($submissionOrder['items'], 'occurrence_id'));
$submittedFirstIndex = array_search($submittedFirst, $submissionOrderIds, true);
$submittedSecondIndex = array_search($submittedSecond, $submissionOrderIds, true);
check(
    $submittedSecondIndex !== false && $submittedFirstIndex !== false
        && $submittedSecondIndex < $submittedFirstIndex,
    'Requests must be ordered by submission time, not by scheduled booking date.'
);
$oldRequestId = createBooking($today->modify('-4 months')->format('Y-m-d'), [], $actors['trainer'])[0];
$recentRequestId = createBooking($today->modify('-2 months')->format('Y-m-d'), [], $actors['trainer'])[0];
$pendingAssignment = $pdo->prepare(
    "SELECT id FROM booking_resource_assignments WHERE occurrence_id = :occurrence_id AND status = 'pending'"
);
$pendingAssignment->execute(['occurrence_id' => $oldRequestId]);
$oldAssignmentId = (int) $pendingAssignment->fetchColumn();
fails(
    fn() => $service->reject([$oldAssignmentId], $manager, " \t\u{00a0} "),
    'Bitte gib eine Begründung für die Ablehnung an'
);
$service->reject([$oldAssignmentId], $manager, 'Terminüberschneidung');
$reasonQuery = $pdo->prepare('SELECT rejection_reason FROM booking_occurrences WHERE id = :id');
$reasonQuery->execute(['id' => $oldRequestId]);
check($reasonQuery->fetchColumn() === 'Terminüberschneidung', 'Persist the required rejection reason.');
foreach ([false, true] as $includeClosed) {
    $listing = $service->requests($actors['trainer'], $includeClosed);
    $visibleIds = array_map('intval', array_column($listing['items'], 'occurrence_id'));
    check(
        in_array($recentRequestId, $visibleIds, true)
            && !in_array($oldRequestId, $visibleIds, true)
            && $listing['total'] === count($listing['items']),
        'Open/all request cutoff mismatch: ' . json_encode([
            'include_closed' => $includeClosed,
            'recent_id' => $recentRequestId,
            'old_id' => $oldRequestId,
            'visible_ids' => $visibleIds,
            'total' => $listing['total'],
            'page_count' => $listing['page_count'],
        ], JSON_THROW_ON_ERROR)
    );
}
$service->editPendingRequest($pendingRequestId, $requestEditData($pendingRequestId, $actors['trainer'], [
    'event_type' => 'match',
    'game_start_time' => '11:45',
    'resource_ids' => [$resources['pitch'][1], $resources['pitch'][2]],
    'title' => 'Updated request',
    'team_name' => 'U15',
    'starts_at' => '2031-03-01T11:15',
    'ends_at' => '2031-03-01T12:45',
    'private_notes' => 'Updated request note',
]), $actors['trainer']);
$pendingRequestQuery = $pdo->prepare(
    'SELECT o.event_type, o.title, o.team_name, o.game_start_time, o.private_notes, o.starts_at, o.ends_at,
            o.status, a.status AS assignment_status, a.resource_id
     FROM booking_occurrences o
     JOIN booking_resource_assignments a ON a.occurrence_id = o.id
     WHERE o.id = :id ORDER BY a.resource_id'
);
$pendingRequestQuery->execute(['id' => $pendingRequestId]);
$updatedPendingRequests = $pendingRequestQuery->fetchAll();
check(
    count($updatedPendingRequests) === 2
        && (int) $updatedPendingRequests[0]['resource_id'] === $resources['pitch'][1]
        && (int) $updatedPendingRequests[1]['resource_id'] === $resources['pitch'][2]
        && $updatedPendingRequests[0]['event_type'] === 'match'
        && $updatedPendingRequests[0]['title'] === 'Updated request'
        && $updatedPendingRequests[0]['team_name'] === 'U15'
        && $updatedPendingRequests[0]['game_start_time'] === '11:45:00'
        && $updatedPendingRequests[0]['private_notes'] === 'Updated request note'
        && $updatedPendingRequests[0]['starts_at'] === Recurrence::toDatabase(
            Recurrence::parseLocalDateTime('2031-03-01T11:15')
        )
        && $updatedPendingRequests[0]['ends_at'] === Recurrence::toDatabase(
            Recurrence::parseLocalDateTime('2031-03-01T12:45')
        )
        && $updatedPendingRequests[0]['status'] === 'pending'
        && $updatedPendingRequests[0]['assignment_status'] === 'pending',
    'Editing a pending request must update all selected creation fields and preserve its pending state.'
);
fails(fn() => createBooking('2031-03-02', [
    'cabin_ids' => [$resources['cabin'][0]],
], $actors['trainer']), 'Kabinen belegen');

$seriesRequestId = createBooking('2031-03-02', [
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 2,
], $actors['trainer'])[0];
$service->editPendingRequest($seriesRequestId, $requestEditData(
    $seriesRequestId,
    $actors['trainer'],
    ['frequency' => 'daily', 'limit_type' => 'count', 'count' => 3],
    'all'
), $actors['trainer']);
$seriesRequest = $service->editablePendingRequest($seriesRequestId, $actors['trainer']);
check(
    $seriesRequest['scope_counts']['all'] === 3
        && $seriesRequest['recurrence_rule']['count'] === 3,
    'Editing a request must preserve the create form recurrence fields and update the pending series.'
);

$approvalSeriesIds = createBooking('2031-03-05', [
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 3,
], $actors['trainer']);
$service->editPendingRequest(
    $approvalSeriesIds[1],
    $requestEditData($approvalSeriesIds[1], $manager, ['cabin_ids' => [$resources['cabin'][0]]], 'future'),
    $manager,
    true
);
$seriesCabins = $pdo->prepare('SELECT COUNT(*) FROM booking_cabin_assignments WHERE occurrence_id = ? AND cabin_id = ?');
foreach ($approvalSeriesIds as $index => $seriesId) {
    $seriesCabins->execute([$seriesId, $resources['cabin'][0]]);
    check((int) $seriesCabins->fetchColumn() === ($index === 0 ? 0 : 1), 'Approval must attach cabins only to the selected series occurrences.');
}
$approvalSeriesGroup = $pdo->prepare('SELECT group_id FROM booking_occurrences WHERE id = ?');
$approvalSeriesGroup->execute([$approvalSeriesIds[1]]);
$approvedFutureGroupId = (int) $approvalSeriesGroup->fetchColumn();
$approvedFutureRows = array_values(array_filter(
    $service->requests($manager, true, 1, 50)['items'],
    static fn(array $request): bool => (int) $request['group_id'] === $approvedFutureGroupId
));
check(
    $approvedFutureRows !== []
        && array_reduce(
            $approvedFutureRows,
            static fn(bool $retained, array $request): bool => $retained
                && $request['requester_name'] === 'trainer',
            true
        ),
    'Approving future occurrences in a series must preserve the requester in the manager list.'
);

$approvalRequestId = createBooking('2031-03-03', [
    'resource_ids' => [$resources['pitch'][0], $resources['pitch'][1]],
], $actors['trainer'])[0];
$approvalRequester = $pdo->prepare(
    'SELECT g.requested_by FROM booking_occurrences o JOIN booking_groups g ON g.id = o.group_id WHERE o.id = ?'
);
$approvalRequester->execute([$approvalRequestId]);
$originalRequesterId = (int) $approvalRequester->fetchColumn();
$staffRequests = array_values(array_filter(
    $service->requests($manager)['items'],
    static fn(array $request): bool => (int) $request['occurrence_id'] === $approvalRequestId
));
check(
    count($staffRequests) === 1
        && count(explode(',', $staffRequests[0]['pending_assignment_ids'])) === 2,
    'Staff must see one grouped request with every pending place assignment.'
);
$pdo->prepare(
    "INSERT INTO users (username, name, role, status) VALUES ('request-list', 'Request List', 'trainer', 'active')"
)->execute();
$paginationActor = ['id' => (int) $pdo->lastInsertId(), 'role' => 'trainer'];
$paginationRequests = [];
for ($day = 1; $day <= 21; $day++) {
    $paginationRequests[] = createBooking(sprintf('2032-06-%02d', $day), [], $paginationActor)[0];
}
$paginationEvent = $service->events('2032-06-01', '2032-06-02', 'pitch', false)[0];
$service->reject([$paginationEvent['assignment_id']], $manager, 'Nicht verfügbar');
$openListing = $service->requests($paginationActor, false, 1, 10);
$allListingPageOne = $service->requests($paginationActor, true, 1, 10);
$allListingPageTwo = $service->requests($paginationActor, true, 2, 10);
$allListingPageThree = $service->requests($paginationActor, true, 3, 10);
check(
    $openListing['total'] === 20 && count($openListing['items']) === 10 && $openListing['page_count'] === 2,
    'The default request list must include only open requests.'
);
check(
    $allListingPageOne['total'] === 21
        && count($allListingPageOne['items']) === 10
        && $allListingPageOne['page_count'] === 3
        && count($allListingPageTwo['items']) === 10
        && count($allListingPageThree['items']) === 1
        && in_array(
            $paginationRequests[0],
            array_map('intval', array_column($allListingPageThree['items'], 'occurrence_id')),
            true
        ),
    'The all-requests view must include closed requests and paginate ten entries at a time.'
);
fails(fn() => $service->editPendingRequest(
    $approvalRequestId,
    $requestEditData($approvalRequestId, $actors['trainer']),
    $actors['trainer'],
    true
), 'Rechte');
fails(fn() => $service->editPendingRequest(
    $approvalRequestId,
    $requestEditData($approvalRequestId, $manager, ['cabin_ids' => [$resources['cabin'][0]]]),
    $manager
), 'Kabinen belegen');
$approvalResult = $service->editPendingRequest(
    $approvalRequestId,
    $requestEditData($approvalRequestId, $manager, ['title' => 'Reviewed request', 'cabin_ids' => $resources['cabin']]),
    $manager,
    true
);
$approvedAssignments = $pdo->prepare(
    "SELECT COUNT(*) FROM booking_resource_assignments
     WHERE occurrence_id = :id AND status = 'confirmed'"
);
$approvedAssignments->execute(['id' => $approvalRequestId]);
check(
    $approvalResult['approved'] === 2 && (int) $approvedAssignments->fetchColumn() === 2,
    'Approving from the editor must approve every pending place assignment atomically with edits.'
);
$seriesCabins->execute([$approvalRequestId, $resources['cabin'][0]]);
check((int) $seriesCabins->fetchColumn() === 1, 'Approval from the editor must attach selected cabins.');

$directApprovalId = createBooking('2031-03-06', ['resource_ids' => $resources['pitch']], $actors['trainer'])[0];
$directAssignments = $pdo->prepare("SELECT id FROM booking_resource_assignments WHERE occurrence_id = ? ORDER BY id");
$directAssignments->execute([$directApprovalId]);
$directIds = array_map('intval', $directAssignments->fetchAll(PDO::FETCH_COLUMN));
fails(fn() => $service->approve([$directIds[0]], $actors['trainer'], [$resources['cabin'][0]]), 'Rechte');
fails(fn() => $service->approve([$directIds[0]], $manager, [$resources['pitch'][0]]), 'ungültig');
$service->approve([$directIds[1]], $manager, [$resources['cabin'][0]]);
$partlyApprovedCabins = array_values(array_filter(
    $service->events('2031-03-06', '2031-03-07', 'cabin', false),
    static fn(array $event): bool => $event['occurrence_id'] === $directApprovalId
));
check(
    count($partlyApprovedCabins) === 1 && $partlyApprovedCabins[0]['status'] === 'confirmed'
        && $partlyApprovedCabins[0]['assignment_id'] === $directIds[1],
    'A cabin attached to a partially approved booking must represent the confirmed assignment.'
);
$service->approve([$directIds[0]], $manager, [$resources['cabin'][0], $resources['cabin'][1]]);
foreach ($resources['cabin'] as $cabinId) {
    $seriesCabins->execute([$directApprovalId, $cabinId]);
    check((int) $seriesCabins->fetchColumn() === 1, 'Direct approval must preserve existing cabins without duplicates.');
}
fails(fn() => $service->approve([$directIds[0]], $manager, [$resources['cabin'][0]]), 'offenen Platzanfragen');
$approvalRequester->execute([$approvalRequestId]);
check(
    (int) $approvalRequester->fetchColumn() === $originalRequesterId
        && $originalRequesterId === (int) $actors['trainer']['id'],
    'Approving a request must preserve the original requester.'
);
$approvedRequestRow = array_values(array_filter(
    $service->requests($manager, true, 1, 50)['items'],
    static fn(array $request): bool => (int) $request['occurrence_id'] === $approvalRequestId
));
check(
    count($approvedRequestRow) === 1 && $approvedRequestRow[0]['requester_name'] === 'trainer',
    'The manager request list must continue to show the original requester after approval.'
);
$directBookingIds = [
    createBooking('2031-03-04', ['title' => 'Manager direct booking'], $manager)[0],
    createBooking('2031-03-04', ['title' => 'Admin direct booking'], $admin)[0],
];
$directBookingPlaceholders = implode(',', array_fill(0, count($directBookingIds), '?'));
$directBookingGroups = $pdo->prepare(
    "SELECT group_id FROM booking_occurrences WHERE id IN ({$directBookingPlaceholders})"
);
$directBookingGroups->execute($directBookingIds);
$directBookingGroupIds = array_map('intval', $directBookingGroups->fetchAll(PDO::FETCH_COLUMN));
$listedDirectBookings = array_values(array_filter(
    $service->requests($manager, true, 1, 50)['items'],
    static fn(array $request): bool => in_array((int) $request['group_id'], $directBookingGroupIds, true)
));
check(
    $listedDirectBookings === [],
    'Direct manager and admin bookings must not appear in the request list.'
);

$overnightBus = createBooking('2031-11-01', [
    'event_type' => 'bus', 'resource_mode' => 'bus', 'resource_ids' => [$resources['bus'][0]],
    'title' => 'Overnight bus', 'starts_at' => '2031-11-01T22:00',
    'ends_at' => '2031-11-02T01:00', 'frequency' => 'none',
])[0];
$overnightDetails = $service->editableOccurrence($overnightBus, $admin);
check(
    (new DateTimeImmutable($overnightDetails['end']))->format('Y-m-d\TH:i') === '2031-11-02T01:00',
    'A booking can end on the next day.'
);

fails(fn() => createBooking('2031-04-02', [
    'event_type' => 'match', 'opponent' => 'Gegner', 'game_start_time' => '09:45',
]), 'innerhalb des gebuchten Zeitraums');
fails(fn() => createBooking('2031-04-02', [
    'event_type' => 'match', 'opponent' => 'Gegner', 'game_start_time' => '11:30',
]), 'innerhalb des gebuchten Zeitraums');

$multiDayRequest = createBooking('2031-11-04', [
    'starts_at' => '2031-11-04T10:00', 'ends_at' => '2031-11-06T11:30',
], $actors['trainer'])[0];
$multiDayRequestDetails = $service->editablePendingRequest($multiDayRequest, $actors['trainer']);
check(
    (new DateTimeImmutable($multiDayRequestDetails['end']))->format('Y-m-d\TH:i') === '2031-11-06T11:30',
    'A multi-day booking request can be created.'
);

$multiDaySeries = createBooking('2031-11-08', [
    'starts_at' => '2031-11-08T10:00', 'ends_at' => '2031-11-10T11:30',
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 2,
]);
$multiDaySeriesDates = $pdo->prepare(
    'SELECT starts_at, ends_at FROM booking_occurrences WHERE id IN (?, ?) ORDER BY occurrence_no'
);
$multiDaySeriesDates->execute($multiDaySeries);
$multiDaySeriesDates = $multiDaySeriesDates->fetchAll(PDO::FETCH_ASSOC);
check(
    count($multiDaySeriesDates) === 2
        && $multiDaySeriesDates[1]['starts_at'] === Recurrence::toDatabase(new DateTimeImmutable('2031-11-09T10:00:00+01:00'))
        && $multiDaySeriesDates[1]['ends_at'] === Recurrence::toDatabase(new DateTimeImmutable('2031-11-11T11:30:00+01:00')),
    'Recurring multi-day bookings must preserve the occurrence duration.'
);
$service->editOccurrence($multiDaySeries[0], editData($multiDaySeries[0], [
    'starts_at' => '2031-11-12T10:30', 'ends_at' => '2031-11-14T12:00',
], 'all'), $manager);
$multiDayEditedSeries = $pdo->prepare(
    'SELECT starts_at, ends_at FROM booking_occurrences WHERE id IN (?, ?) ORDER BY occurrence_no'
);
$multiDayEditedSeries->execute($multiDaySeries);
$multiDayEditedSeries = $multiDayEditedSeries->fetchAll(PDO::FETCH_ASSOC);
check(
    count($multiDayEditedSeries) === 2
        && $multiDayEditedSeries[1]['starts_at'] === Recurrence::toDatabase(new DateTimeImmutable('2031-11-13T10:30:00+01:00'))
        && $multiDayEditedSeries[1]['ends_at'] === Recurrence::toDatabase(new DateTimeImmutable('2031-11-15T12:00:00+01:00')),
    'Editing a multi-day series must preserve each occurrence duration.'
);

fails(fn() => $service->create([
    'event_type' => 'bus', 'resource_mode' => 'bus', 'resource_ids' => [$resources['bus'][0]],
    'title' => 'Invalid bus', 'starts_at' => '2031-11-01T22:00',
    'ends_at' => '2031-11-01T21:00', 'frequency' => 'none',
], $admin), 'nach dem Beginn liegen');

$id = createBooking('2031-04-01', ['cabin_ids' => [$resources['cabin'][0]]])[0];
$service->editOccurrence($id, editData($id, [
    'event_type' => 'match', 'resource_ids' => [$resources['pitch'][1], $resources['pitch'][2]],
    'game_start_time' => '10:30',
    'cabin_ids' => [$resources['cabin'][1]], 'title' => 'Updated title', 'private_notes' => 'Updated note',
]), $manager);
$details = $service->editableOccurrence($id, $admin);
check(
    $details['event_type'] === 'match' && $details['title'] === 'Updated title'
        && $details['game_start_time'] === '10:30:00',
    'Persist the category, title, and game start time.'
);
$gameEvents = $service->events('2031-04-01', '2031-04-02', 'pitch', true);
check(
    count(array_filter(
        $gameEvents,
        static fn(array $event): bool => (int) $event['occurrence_id'] === $id
            && $event['game_start_time'] === '10:30:00'
    )) === 2,
    'Expose the saved game start time for every assigned calendar resource.'
);
fails(fn() => createBooking('2031-04-02', ['event_type' => 'match', 'opponent' => 'Gegner']), 'gültigen Anstoß');
check($details['resource_ids'] === [$resources['pitch'][1], $resources['pitch'][2]], 'Replace the selected pitches.');
check($details['cabin_ids'] === [$resources['cabin'][1]] && $details['private_notes'] === 'Updated note', 'Persist cabins and notes.');
$events = $service->events('2031-04-01', '2031-04-02', 'pitch', true);
check(count($events) === 2, 'Both booked pitches must appear in the calendar.');
foreach ($events as $event) {
    check($event['resource_names'] === 'pitch1, pitch2', 'Event details must list all confirmed resources.');
    check($event['private_notes'] === $details['private_notes'], 'Staff details must include the editable notes.');
    check($event['cabins'] === 'cabin1' && $event['recurrence_rule'] === null, 'Expose cabins and single-booking recurrence.');
}
$publicEvents = $service->events('2031-04-01', '2031-04-02', 'pitch', false);
foreach ($publicEvents as $event) {
    check($event['private_notes'] === null && !array_key_exists('driver_name', $event), 'Public event details must not leak private or removed fields.');
    check($event['resource_names'] === 'pitch1, pitch2', 'Public details must also list every booked pitch.');
}
foreach (['pitch', 'cabin'] as $calendarType) {
    $trainerEvents = $service->events('2031-04-01', '2031-04-02', $calendarType, false, true);
    check(count($trainerEvents) > 0, 'The authenticated calendar must include the booking.');
    foreach ($trainerEvents as $event) {
        check($event['private_notes'] === 'Updated note', 'Authenticated trainers must see internal notes.');
        check($event['cabin_ids'] === [], 'Staff-only cabin ID metadata must not be exposed to trainers.');
    }
}
$cabinEvents = $service->events('2031-04-01', '2031-04-02', 'cabin', false);
check(
    count($cabinEvents) === 1 && $cabinEvents[0]['occurrence_id'] === $id
        && $cabinEvents[0]['resource_id'] === $resources['cabin'][1]
        && $cabinEvents[0]['is_attached_cabin']
        && $cabinEvents[0]['resource_names'] === 'pitch1, pitch2'
        && $cabinEvents[0]['private_notes'] === null,
    'The cabin calendar must show each assigned cabin once per booking without private notes.'
);
$staffCabinEvents = $service->events('2031-04-01', '2031-04-02', 'cabin', true);
check($staffCabinEvents[0]['private_notes'] === 'Updated note', 'Staff cabin calendar details retain private notes.');
fails(fn() => $service->editableOccurrence($id, $actors['trainer']), 'Rechte');
fails(fn() => $service->editOccurrence($id, editData($id), $actors['trainer']), 'Rechte');

createBooking('2031-04-01', [
    'resource_ids' => [$resources['pitch'][0]], 'cabin_ids' => [$resources['cabin'][1]],
    'starts_at' => '2031-04-01T12:00', 'ends_at' => '2031-04-01T13:30',
]);
fails(fn() => createBooking('2031-04-02', [
    'resource_mode' => 'cabin', 'resource_ids' => [$resources['cabin'][0]],
]), 'nur zusammen mit einem Platz');
fails(fn() => $service->editOccurrence($id, editData($id, [
    'resource_mode' => 'cabin', 'resource_ids' => [$resources['cabin'][0]],
]), $manager), 'nur zusammen mit einem Platz');
$conflicting = editData($id, [
    'starts_at' => '2031-04-01T12:00', 'ends_at' => '2031-04-01T13:30', 'game_start_time' => '12:30',
]);
$service->editOccurrence($id, $conflicting, $manager);
check(
    str_contains($service->editableOccurrence($id, $admin)['start'], 'T12:00:00'),
    'Managers must be able to move bookings into occupied cabin times without an override.'
);
check((int) $pdo->query('SELECT COUNT(*) FROM booking_overrides')->fetchColumn() === 0, 'Double bookings no longer require conflict overrides.');

$series = createBooking('2031-05-01', ['frequency' => 'daily', 'limit_type' => 'count', 'count' => 3]);
check($service->previewRecurrence([
    'starts_at' => '2032-01-31T10:00', 'ends_at' => '2032-01-31T11:30',
    'frequency' => 'monthly', 'interval' => 1, 'limit_type' => 'count', 'count' => 3,
], $admin) === '2032-05-31', 'Preview must skip months without the start day.');
check($service->previewRecurrence([
    'starts_at' => '2031-05-01T10:00', 'ends_at' => '2031-05-01T11:30',
    'frequency' => 'weekly', 'interval' => 1, 'limit_type' => 'until', 'until' => '2031-05-17',
], $admin) === '2031-05-15', 'Preview must show the last occurrence, not simply the end date.');
$previewData = editData($series[1], [], 'all');
$previewData['mode'] = 'edit';
check($service->previewRecurrence($previewData, $admin) === '2031-05-03',
    'An unchanged series must use the actual last occurrence when editing from its middle.');
fails(fn() => $service->previewRecurrence($previewData, $actors['trainer']), 'nicht gefunden');
$changedPreview = array_replace($previewData, ['frequency' => 'weekly', 'count' => 4]);
check($service->previewRecurrence($changedPreview, $manager) === '2031-05-16',
    'A changed rule must use the first occurrence of the selected scope as its anchor.');
$exceptionSeries = createBooking('2031-05-10', ['frequency' => 'daily', 'limit_type' => 'count', 'count' => 3]);
$service->editOccurrence($exceptionSeries[2], editData($exceptionSeries[2], [
    'starts_at' => '2031-05-16T10:00', 'ends_at' => '2031-05-16T11:30',
]), $manager);
$exceptionPreview = editData($exceptionSeries[0], [], 'all');
$exceptionPreview['mode'] = 'edit';
check($service->previewRecurrence($exceptionPreview, $admin) === '2031-05-16',
    'Preview must preserve moved occurrences when the rule is unchanged.');
$exceptionPreview['scope'] = 'one';
$exceptionPreview['count'] = 1;
check($service->previewRecurrence($exceptionPreview, $admin) === '2031-05-10',
    'Preview must respect the selected scope.');
foreach ($service->events('2031-05-01', '2031-05-04', 'pitch', false) as $event) {
    check(
        $event['recurrence_rule'] === $service->editableOccurrence($event['occurrence_id'], $admin)['recurrence_rule'],
        'Calendar details must expose the same recurrence rule as editing.'
    );
}
$service->editOccurrence($series[1], editData($series[1], ['title' => 'Only one']), $manager);
check($service->editableOccurrence($series[0], $admin)['title'] === 'Original title', 'Single edits must not change earlier dates.');
check($service->editableOccurrence($series[2], $admin)['title'] === 'Original title', 'Single edits must not change later dates.');
$service->editOccurrence($series[1], editData($series[1], [
    'title' => 'Future title', 'event_type' => 'external', 'resource_ids' => [$resources['pitch'][3]],
], 'future'), $manager);
check($service->editableOccurrence($series[0], $admin)['title'] === 'Original title', 'Future edits must preserve earlier dates.');
check($service->editableOccurrence($series[2], $admin)['title'] === 'Future title', 'Future edits must update later dates.');
check($service->editableOccurrence($series[1], $admin)['scope_counts']['all'] === 2, 'Split future occurrences into their own series.');
$result = $service->editOccurrence($series[1], editData($series[1], [
    'frequency' => 'weekly', 'weekdays' => ['MO'], 'limit_type' => 'count', 'count' => 4,
], 'all'), $manager);
check($result['updated'] === 4, 'Changing recurrence must generate the requested number of dates.');
check($service->editableOccurrence($series[1], $admin)['scope_counts']['all'] === 4, 'Expose the updated recurrence.');
$result = $service->editOccurrence($series[1], editData($series[1], ['frequency' => 'none'], 'all'), $manager);
check($result['updated'] === 1 && $service->editableOccurrence($series[1], $admin)['recurrence_rule'] === null, 'Stopping recurrence must remove unneeded dates in scope.');
fails(fn() => $service->editableOccurrence($series[2], $admin), 'nicht gefunden');

$weekly = createBooking('2035-01-01', [
    'frequency' => 'weekly', 'weekdays' => ['WE', 'FR'], 'limit_type' => 'count', 'count' => 3,
]);
$weeklyDetails = $service->editableOccurrence($weekly[0], $admin);
check($weeklyDetails['recurrence_rule']['weekdays'] === ['MO'], 'Weekly series must use the start date weekday.');
$weeklyQuery = $pdo->prepare('SELECT starts_at FROM booking_occurrences WHERE group_id = (SELECT group_id FROM booking_occurrences WHERE id = ?) ORDER BY occurrence_no');
$weeklyQuery->execute([$weekly[0]]);
foreach ($weeklyQuery->fetchAll(PDO::FETCH_COLUMN) as $date) {
    check(Recurrence::fromDatabase($date)->setTimezone(new DateTimeZone('Europe/Berlin'))->format('N') === '1',
        'Each generated weekly occurrence must fall on the start weekday.');
}
$legacyWeekly = createBooking('2035-02-05', [
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 3,
]);
$legacyRule = ['frequency' => 'weekly', 'interval' => 1, 'weekdays' => ['MO', 'WE'],
    'limit_type' => 'count', 'count' => 3, 'until' => null];
$pdo->prepare('UPDATE booking_groups SET recurrence_rule = ? WHERE id = (SELECT group_id FROM booking_occurrences WHERE id = ?)')
    ->execute([json_encode($legacyRule, JSON_THROW_ON_ERROR), $legacyWeekly[0]]);
$service->editOccurrence($legacyWeekly[0], editData($legacyWeekly[0], ['title' => 'Legacy unchanged'], 'all'), $manager);
check($service->editableOccurrence($legacyWeekly[0], $admin)['recurrence_rule']['weekdays'] === ['MO', 'WE'],
    'An unchanged legacy recurrence must retain multiple weekdays.');
$service->editOccurrence($legacyWeekly[0], editData($legacyWeekly[0], ['interval' => 2], 'all'), $manager);
check($service->editableOccurrence($legacyWeekly[0], $admin)['recurrence_rule']['weekdays'] === ['MO'],
    'Changing a legacy recurrence must use only the selected date weekday.');

$single = createBooking('2031-08-01')[0];
$result = $service->editOccurrence($single, editData($single, [
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 2,
]), $manager);
check($result['updated'] === 2, 'A single booking must be convertible into a series.');
$isolated = createBooking('2031-08-10', ['frequency' => 'daily', 'limit_type' => 'count', 'count' => 3]);
$service->editOccurrence($isolated[1], editData($isolated[1], ['frequency' => 'none']), $manager);
check($service->editableOccurrence($isolated[1], $admin)['recurrence_rule'] === null, 'A single occurrence can leave its series.');
check($service->editableOccurrence($isolated[0], $admin)['scope_counts']['all'] === 2, 'Other occurrences must remain in their original series.');

$until = createBooking('2031-08-20', [
    'frequency' => 'daily', 'limit_type' => 'until', 'until' => '2031-08-22',
]);
$service->editOccurrence($until[1], editData($until[1], ['title' => 'Until future'], 'future'), $manager);
check($service->editableOccurrence($until[0], $admin)['recurrence_rule']['until'] === '2031-08-20', 'Splitting an until-based series must bound the old series correctly.');
check($service->editableOccurrence($until[1], $admin)['recurrence_rule']['until'] === '2031-08-22', 'The future series retains its end date.');

$shifted = createBooking('2031-09-01', ['frequency' => 'daily', 'limit_type' => 'count', 'count' => 3]);
$service->editOccurrence($shifted[0], editData($shifted[0], [
    'starts_at' => '2031-09-02T10:00', 'ends_at' => '2031-09-02T11:30',
], 'all'), $manager);
check(str_starts_with($service->editableOccurrence($shifted[2], $admin)['start'], '2031-09-04'), 'Moved dates must not collide with their own old positions.');
$history = createBooking('2031-10-01', ['frequency' => 'daily', 'limit_type' => 'count', 'count' => 3]);
$pdo->prepare("UPDATE booking_occurrences SET status = 'rejected' WHERE id = :id")->execute(['id' => $history[2]]);
$pdo->prepare("UPDATE booking_resource_assignments SET status = 'rejected' WHERE occurrence_id = :id")->execute(['id' => $history[2]]);
$service->editOccurrence($history[0], editData($history[0], ['title' => 'Confirmed only'], 'all'), $manager);
$query = $pdo->prepare('SELECT title, status FROM booking_occurrences WHERE id = :id');
$query->execute(['id' => $history[2]]);
check($query->fetch() === ['title' => 'Original title', 'status' => 'rejected'], 'Series edits must not resurrect or overwrite rejected history.');

foreach (['rejected', 'deleted', 'skipped'] as $status) {
    $pending = createBooking('2033-03-01', [], $actors['trainer'])[0];
    $event = $service->events('2033-03-01', '2033-03-02', 'pitch', false)[0];
    if ($status === 'rejected') {
        $service->reject([$event['assignment_id']], $manager, 'Nicht verfügbar');
    } elseif ($status === 'deleted') {
        $assignmentId = (int) $event['assignment_id'];
        $group = $pdo->prepare('SELECT group_id FROM booking_occurrences WHERE id = :id');
        $group->execute(['id' => $pending]);
        $groupId = (int) $group->fetchColumn();
        $pdo->prepare(
            'INSERT INTO booking_overrides (actor_id, new_assignment_id, conflicting_assignment_id)
             VALUES (:actor_id, :new_assignment_id, :conflicting_assignment_id)'
        )->execute([
            'actor_id' => $manager['id'],
            'new_assignment_id' => $assignmentId,
            'conflicting_assignment_id' => $assignmentId,
        ]);
        $service->deletePendingRequests([$event['assignment_id']], $actors['trainer']);
        $deletedLinks = $pdo->prepare(
            'SELECT
                (SELECT COUNT(*) FROM booking_resource_assignments WHERE id = :assignment_id) AS assignments,
                (SELECT COUNT(*) FROM booking_occurrences WHERE id = :occurrence_id) AS occurrences,
                (SELECT COUNT(*) FROM booking_groups WHERE id = :group_id) AS booking_groups,
                (SELECT COUNT(*) FROM booking_overrides
                 WHERE new_assignment_id = :override_new_id
                    OR conflicting_assignment_id = :override_conflict_id) AS overrides'
        );
        $deletedLinks->execute([
            'assignment_id' => $assignmentId,
            'occurrence_id' => $pending,
            'group_id' => $groupId,
            'override_new_id' => $assignmentId,
            'override_conflict_id' => $assignmentId,
        ]);
        check(
            array_map('intval', $deletedLinks->fetch()) === [
                'assignments' => 0,
                'occurrences' => 0,
                'booking_groups' => 0,
                'overrides' => 0,
            ],
            'Delete all persisted data for an empty request.'
        );
    } else {
        $pdo->prepare("UPDATE booking_resource_assignments SET status = 'skipped' WHERE occurrence_id = :id")
            ->execute(['id' => $pending]);
    }
    check($service->events('2033-03-01', '2033-03-02', 'pitch', false) === [], "$status: Inactive requests must stay hidden.");
    if ($status === 'deleted') {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM booking_occurrences WHERE id = :id');
        $statement->execute(['id' => $pending]);
        check((int) $statement->fetchColumn() === 0, 'Deleted requests must remove their occurrence.');
    }
}

$bus = createBooking('2031-11-01', [
    'event_type' => 'bus', 'resource_mode' => 'bus', 'resource_ids' => [$resources['bus'][0]],
])[0];
$service->editOccurrence($bus, editData($bus, [
    'resource_ids' => [$resources['bus'][1]], 'destination' => 'New destination',
    'purpose' => 'New purpose', 'driver_name' => 'New driver', 'private_notes' => 'Bus note',
    'ends_at' => '2031-11-01T12:00',
]), $manager);
$details = $service->editableOccurrence($bus, $admin);
check($details['resource_ids'] === [$resources['bus'][1]], 'Persist changed vehicle.');
check($details['private_notes'] === 'Bus note', 'Persist internal vehicle notes.');
foreach (['destination', 'purpose', 'driver_name'] as $field) {
    check(!array_key_exists($field, $details), "Removed vehicle field $field must not appear in edit details.");
}
fails(fn() => $service->editOccurrence($bus, editData($bus, ['frequency' => 'daily', 'limit_type' => 'count', 'count' => 2]), $manager), 'nicht als Serie');
fails(fn() => $service->editOccurrence($bus, editData($bus, ['title' => '  ']), $manager), 'Fahrtzweck');
fails(fn() => $service->editOccurrence($bus, editData($bus, ['resource_ids' => [$resources['pitch'][0]]]), $manager), 'Buchungsart');
$pdo->prepare('UPDATE resources SET is_active = 0 WHERE id = :id')->execute(['id' => $resources['bus'][1]]);
fails(fn() => $service->editOccurrence($bus, editData($bus), $manager), 'deaktiviert');

$public = $service->events('2031-04-01', '2031-04-02', 'pitch', false);
foreach ($public as $event) {
    check($event['private_notes'] === null && !array_key_exists('driver_name', $event), 'Keep private and removed editing details out of the public calendar.');
}
check(
    (int) $pdo->query(
        'SELECT COUNT(*) FROM booking_groups g LEFT JOIN booking_occurrences o ON o.group_id = g.id WHERE o.id IS NULL'
    )->fetchColumn() === 0,
    'Splitting single bookings must not leave empty booking groups behind.'
);

foreach (['training', 'match', 'external', 'bus'] as $eventType) {
    $isBus = $eventType === 'bus';
    $data = [
        'event_type' => $eventType, 'resource_mode' => $isBus ? 'bus' : 'pitch',
        'resource_ids' => [$resources[$isBus ? 'bus' : 'pitch'][0]],
        'cabin_ids' => $isBus ? [] : [$resources['cabin'][0]],
        'title' => 'Parallel ' . $eventType, 'driver_name' => $isBus ? 'Private driver' : null,
    ] + ($eventType === 'match' ? ['game_start_time' => '10:30'] : []);
    $first = createBooking('2033-01-01', $data)[0];
    $second = createBooking('2033-01-01', $data, $manager)[0];
    check($first !== $second, "$eventType: Identical resource and cabin bookings must be accepted.");
    $service->editOccurrence($second, editData($second, ['starts_at' => '2033-01-01T10:15']), $manager);
    if ($eventType === 'external') continue;

    $requestData = array_replace($data, ['cabin_ids' => []]);
    $pending = createBooking('2033-01-01', $requestData, $actors['trainer'])[0];
    $type = $isBus ? 'bus' : 'pitch';
    $public = $service->events('2033-01-01', '2033-01-02', $type, false);
    $request = array_values(array_filter($public, fn(array $event): bool => $event['occurrence_id'] === $pending));
    check(count($request) === 1 && $request[0]['status'] === 'pending', "$eventType: Open requests must be publicly visible.");
    check($request[0]['event_type'] === $eventType, 'Requests must preserve their category.');
    check(!array_key_exists('driver_name', $request[0]) && $request[0]['private_notes'] === null, 'Public requests must not expose private or removed details.');
    check($request[0]['resource_names'] !== null, 'Pending resource names must appear in the details.');
    fails(fn() => $service->approve([$request[0]['assignment_id']], $actors['trainer']), 'Rechte');
    fails(fn() => $service->cancel($request[0]['assignment_id'], $manager), 'nicht gefunden');
    $result = $service->approve([$request[0]['assignment_id']], $manager);
    check($result['approved'] === 1, 'Managers must approve overlapping requests without skipping them.');
    $approved = array_values(array_filter(
        $service->events('2033-01-01', '2033-01-02', $type, false),
        fn(array $event): bool => $event['occurrence_id'] === $pending
    ));
    check(count($approved) === 1 && $approved[0]['status'] === 'confirmed', 'Approved requests remain visible with confirmed status.');
    $service->cancel($approved[0]['assignment_id'], $manager);
    check(
        count(array_filter(
            $service->events('2033-01-01', '2033-01-02', $type, false),
            fn(array $event): bool => $event['occurrence_id'] === $pending
        )) === 0,
        'Cancelled bookings must disappear from the calendar.'
    );
}

$pending = createBooking('2033-02-01', [
    'resource_ids' => [$resources['pitch'][0], $resources['pitch'][1]],
], $actors['trainer'])[0];
$public = $service->events('2033-02-01', '2033-02-02', 'pitch', false);
check(count($public) === 2 && $public[0]['resource_names'] === 'pitch0, pitch1', 'Show all requested resources before approval.');
$service->approve([$public[0]['assignment_id']], $manager);
$partial = $service->events('2033-02-01', '2033-02-02', 'pitch', false);
check(
    count($partial) === 2 && array_column($partial, 'status') === ['confirmed', 'pending'],
    'Partially approved bookings must show both the confirmed and pending resource assignments.'
);
check($partial[0]['occurrence_status'] === 'pending', 'Expose aggregate status to guard editing partially approved bookings.');
$service->reject([$partial[1]['assignment_id']], $manager, 'Ressource bereits belegt');
$public = $service->events('2033-02-01', '2033-02-02', 'pitch', false);
check(count($public) === 1 && $public[0]['resource_names'] === 'pitch0', 'Rejected resources must disappear from public details.');
$service->cancel($public[0]['assignment_id'], $manager);

$series = createBooking('2033-04-01', ['frequency' => 'daily', 'limit_type' => 'count', 'count' => 3]);
createBooking('2033-04-01', ['frequency' => 'daily', 'limit_type' => 'count', 'count' => 3], $manager);
$service->editOccurrence($series[0], editData($series[0], ['starts_at' => '2033-04-01T10:15'], 'all'), $manager);
check(count($service->events('2033-04-01', '2033-04-04', 'pitch', false)) === 6, 'Overlapping series must be accepted when creating and editing.');

$cancelSeries = createBooking('2033-05-01', [
    'resource_ids' => [$resources['pitch'][0], $resources['pitch'][1]],
    'cabin_ids' => [$resources['cabin'][0]],
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 4,
]);

$approvedRequestSeries = createBooking('2033-03-01', [
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 3,
    'title' => 'Approved recurring request',
], $actors['trainer']);
$seriesPlaceholders = implode(',', array_fill(0, count($approvedRequestSeries), '?'));
$pendingSeriesAssignments = $pdo->prepare(
    "SELECT id FROM booking_resource_assignments
     WHERE occurrence_id IN ({$seriesPlaceholders}) AND status = 'pending'"
);
$pendingSeriesAssignments->execute($approvedRequestSeries);
$service->approve(array_map('intval', $pendingSeriesAssignments->fetchAll(PDO::FETCH_COLUMN)), $manager);
$seriesGroupQuery = $pdo->prepare('SELECT group_id FROM booking_occurrences WHERE id = ?');
$seriesGroupQuery->execute([$approvedRequestSeries[0]]);
$approvedRequestGroupId = (int) $seriesGroupQuery->fetchColumn();
$managerSeriesRows = array_values(array_filter(
    $service->requests($manager, true, 1, 50)['items'],
    static fn(array $request): bool => (int) $request['group_id'] === $approvedRequestGroupId
));
check(
    count($managerSeriesRows) === 1
        && (int) $managerSeriesRows[0]['is_series_summary'] === 1
        && (int) $managerSeriesRows[0]['occurrence_count'] === 3
        && $managerSeriesRows[0]['assignment_status'] === 'confirmed'
        && $managerSeriesRows[0]['requester_name'] === 'trainer',
    'Managers must see approved recurring requests as one series entry.'
);
$trainerSeriesRows = array_values(array_filter(
    $service->requests($actors['trainer'], true, 1, 50)['items'],
    static fn(array $request): bool => (int) $request['group_id'] === $approvedRequestGroupId
));
check(
    count($trainerSeriesRows) === 1 && (int) $trainerSeriesRows[0]['occurrence_count'] === 3,
    'Trainers see approved recurring requests as one series entry.'
);

$seriesEvents = $service->events('2033-05-01', '2033-05-05', 'pitch', false);
$targetEvent = array_values(array_filter(
    $seriesEvents,
    fn(array $event): bool => $event['occurrence_id'] === $cancelSeries[1]
        && $event['resource_id'] === $resources['pitch'][0]
))[0];
$cabinCancelResult = $service->cancelCabin($cancelSeries[1], $resources['cabin'][0], $manager, 'future');
check($cabinCancelResult['mail_attempted'] === false, 'Direct cabin cancellation must not attempt an email.');
$cabinAssignments = $pdo->prepare(
    'SELECT COUNT(*) FROM booking_cabin_assignments WHERE cabin_id = :cabin_id AND occurrence_id IN (:first, :second, :third, :fourth)'
);
$cabinAssignments->execute([
    'cabin_id' => $resources['cabin'][0],
    'first' => $cancelSeries[0], 'second' => $cancelSeries[1],
    'third' => $cancelSeries[2], 'fourth' => $cancelSeries[3],
]);
check((int) $cabinAssignments->fetchColumn() === 1, 'Future cabin cancellation must preserve only earlier cabin assignments.');
$cancelResult = $service->cancel($targetEvent['assignment_id'], $manager, 'future');
check($cancelResult['cancelled'] === 3, 'Future cancellation must remove all selected and later booking occurrences.');
check($cancelResult['mail_attempted'] === false, 'Direct booking cancellation must not attempt an email.');
$seriesEvents = $service->events('2033-05-01', '2033-05-05', 'pitch', false);
check(
    count($seriesEvents) === 2
        && count(array_filter($seriesEvents, fn(array $event): bool => $event['occurrence_id'] === $cancelSeries[0])) === 2,
    'Future cancellation must preserve only the earlier occurrence and remove all later resource assignments.'
);
$cabinAssignments->execute([
    'cabin_id' => $resources['cabin'][0],
    'first' => $cancelSeries[0], 'second' => $cancelSeries[1],
    'third' => $cancelSeries[2], 'fourth' => $cancelSeries[3],
]);
check((int) $cabinAssignments->fetchColumn() === 1, 'Future booking cancellation must remove cabins from deleted occurrences.');

$legacy = createBooking('2032-04-01')[0];
$pdo->prepare('UPDATE booking_resource_assignments SET resource_id = :cabin WHERE occurrence_id = :id')
    ->execute(['cabin' => $resources['cabin'][0], 'id' => $legacy]);
fails(fn() => $service->editableOccurrence($legacy, $admin), 'nur zusammen mit einem Platz');
$periodSeries = createBooking('2038-03-27', [
    'resource_ids' => [$resources['pitch'][0], $resources['pitch'][1]],
    'cabin_ids' => [$resources['cabin'][0]],
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 4,
]);
$periodRequest = createBooking('2038-03-28', [
    'resource_ids' => [$resources['pitch'][2], $resources['pitch'][3]],
], $actors['trainer'])[0];
$pendingIds = $service->pendingSeriesAssignmentIds($periodRequest, $manager);
$service->approve([$pendingIds[0]], $manager);
$periodBus = createBooking('2038-03-28', [
    'event_type' => 'bus', 'resource_mode' => 'bus', 'resource_ids' => [$resources['bus'][0]],
])[0];
fails(fn() => $service->deleteInPeriod('2038-03-28', '2038-03-29', 'all', $actors['trainer']), 'Rechte');
fails(fn() => $service->deleteInPeriod('2038-03-29', '2038-03-28', 'all', $admin), 'Bis-Datum');
fails(fn() => $service->deleteInPeriod('2038-02-30', '2038-03-28', 'all', $admin), 'gültig');
fails(fn() => $service->deleteInPeriod('2038-03-28', '2038-03-29', 'invalid', $admin), 'Auswahl');
$deleted = $service->deleteInPeriod('2038-03-28', '2038-03-29', 'manual', $manager);
check($deleted['affected'] === 4 && $deleted['deleted'] === 4 && $deleted['assignments'] === 7,
    'Manual period deletion must include both dates, vehicles and all assignments of mixed requests.');
fails(fn() => $service->editableOccurrence($periodRequest, $admin), 'nicht gefunden');
check($service->editableOccurrence($periodSeries[0], $admin)['cabin_ids'] === [$resources['cabin'][0]]
    && $service->editableOccurrence($periodSeries[3], $admin)['cabin_ids'] === [$resources['cabin'][0]],
    'Period deletion must preserve outside series occurrences and their cabins.');
$closed = createBooking('2038-04-01', [], $actors['trainer'])[0];
$service->reject($service->pendingSeriesAssignmentIds($closed, $manager), $manager, 'Test');
$open = createBooking('2038-04-01', ['resource_ids' => [$resources['pitch'][1]]], $actors['trainer'])[0];
check($service->deleteInPeriod('2038-04-01', '2038-04-01', 'all', $admin)['deleted'] === 2,
    'All-period deletion must include open and rejected requests.');
check($service->deleteInPeriod('2038-04-01', '2038-04-01', 'all', $admin)['affected'] === 0,
    'Repeated period deletion must report no matches.');
$service->deleteInPeriod('2038-03-27', '2038-03-30', 'all', $admin);
fails(fn() => $service->editableOccurrence($periodSeries[0], $admin), 'nicht gefunden');
$boundaryBefore = createBooking('2038-03-27', [
    'starts_at' => '2038-03-27T23:58', 'ends_at' => '2038-03-27T23:59',
])[0];
$boundaryStart = createBooking('2038-03-28', [
    'starts_at' => '2038-03-28T00:00', 'ends_at' => '2038-03-28T01:00',
    'resource_ids' => [$resources['pitch'][1]], 'cabin_ids' => [$resources['cabin'][1]],
])[0];
$boundaryLast = createBooking('2038-03-28', [
    'starts_at' => '2038-03-28T23:58', 'ends_at' => '2038-03-28T23:59',
])[0];
$boundaryAfter = createBooking('2038-03-29', [
    'starts_at' => '2038-03-29T00:00', 'ends_at' => '2038-03-29T01:00',
    'resource_ids' => [$resources['pitch'][1]],
])[0];
$boundaryUpdate = $pdo->prepare('UPDATE booking_occurrences SET starts_at = ?, ends_at = ? WHERE id = ?');
foreach ([[$boundaryBefore, '2038-03-27', '2038-03-28'], [$boundaryLast, '2038-03-28', '2038-03-29']] as [$id, $day, $nextDay]) {
    $boundaryUpdate->execute([
        Recurrence::toDatabase(Recurrence::parseLocalDateTime($day . 'T23:59')),
        Recurrence::toDatabase(Recurrence::parseLocalDateTime($nextDay . 'T00:01')),
        $id,
    ]);
}
$assignmentFor = $pdo->prepare('SELECT id FROM booking_resource_assignments WHERE occurrence_id = ?');
$assignmentFor->execute([$boundaryBefore]);
$outsideAssignment = (int) $assignmentFor->fetchColumn();
$assignmentFor->execute([$boundaryStart]);
$insideAssignment = (int) $assignmentFor->fetchColumn();
$pdo->prepare(
    'INSERT INTO booking_overrides (new_assignment_id, conflicting_assignment_id, actor_id) VALUES (?, ?, ?)'
)->execute([$insideAssignment, $outsideAssignment, $admin['id']]);
$overrideId = (int) $pdo->lastInsertId();
check($service->deleteInPeriod('2038-03-28', '2038-03-28', 'all', $admin)['deleted'] === 2,
    'The local DST day must include midnight and 23:59, not adjacent days.');
check($service->editableOccurrence($boundaryBefore, $admin)['occurrence_id'] === $boundaryBefore
    && $service->editableOccurrence($boundaryAfter, $admin)['occurrence_id'] === $boundaryAfter,
    'An overlapping term starting before the range and the next midnight must survive.');
$overrideCheck = $pdo->prepare('SELECT COUNT(*) FROM booking_overrides WHERE id = ?');
$overrideCheck->execute([$overrideId]);
check((int) $overrideCheck->fetchColumn() === 0, 'Remove override references, including references to surviving assignments.');
$cabinCheck = $pdo->prepare('SELECT COUNT(*) FROM booking_cabin_assignments WHERE occurrence_id = ?');
$cabinCheck->execute([$boundaryStart]);
check((int) $cabinCheck->fetchColumn() === 0, 'Remove cabins of deleted occurrences.');
check((int) $pdo->query(
    'SELECT COUNT(*) FROM booking_groups g WHERE NOT EXISTS (SELECT 1 FROM booking_occurrences o WHERE o.group_id = g.id)'
)->fetchColumn() === 0, 'Period deletion must not leave empty booking groups.');

$cabinRows = [
    ['id' => (string) $resources['cabin'][0], 'name' => '', 'label' => 'Heim'],
    ['id' => 'custom', 'name' => 'Gästekabine', 'label' => 'Gastverein'],
];
$cabinSeries = createBooking('2041-01-03', [
    'cabin_rows' => $cabinRows, 'frequency' => 'weekly', 'limit_type' => 'count', 'count' => 2,
]);
$details = $service->editableOccurrence($cabinSeries[0], $admin);
check(count($details['cabins_detail']) === 2, 'The editor must return both cabin rows.');
$customDetails = array_values(array_filter($details['cabins_detail'], static fn(array $c): bool => $c['is_custom']));
check(count($customDetails) === 1 && $customDetails[0]['label'] === 'Gastverein', 'Preserve custom names and labels.');
$events = $service->events('2041-01-03T00:00:00+01:00', '2041-01-04T00:00:00+01:00', 'cabin', false, true, $actors['trainer'], true);
$theseEvents = array_values(array_filter($events, static fn(array $event): bool => $event['occurrence_id'] === $cabinSeries[0]));
check(count($theseEvents) === 2 && in_array('Gastverein', array_column($theseEvents, 'cabin_label'), true)
    && in_array('Heim', array_column($theseEvents, 'cabin_label'), true), 'Expose each cabin label to logged-in users.');
foreach (['pitch', 'cabin'] as $calendarType) {
    $calendarEvents = $service->events('2041-01-03T00:00:00+01:00', '2041-01-04T00:00:00+01:00', $calendarType, false, true, $actors['trainer'], true);
    $calendarEvents = array_values(array_filter($calendarEvents, static fn(array $event): bool => $event['occurrence_id'] === $cabinSeries[0]));
    check($calendarEvents !== [], 'The booking must be visible in each relevant calendar.');
    foreach ($calendarEvents as $event) {
        check(count($event['cabins_detail']) === 2
            && in_array('Gastverein', array_column($event['cabins_detail'], 'label'), true)
            && in_array('Heim', array_column($event['cabins_detail'], 'label'), true),
            'Logged-in users must see each cabin and its individual label.');
    }
}
$publicCabinEvents = $service->events('2041-01-03', '2041-01-04', 'pitch', false);
$publicCabinEvents = array_values(array_filter($publicCabinEvents, static fn(array $event): bool => $event['occurrence_id'] === $cabinSeries[0]));
check($publicCabinEvents !== [] && !str_contains(json_encode($publicCabinEvents, JSON_THROW_ON_ERROR), 'Gastverein')
    && !str_contains(json_encode($publicCabinEvents, JSON_THROW_ON_ERROR), 'Heim')
    && str_contains($publicCabinEvents[0]['cabins'], 'Gästekabine')
    && !isset($publicCabinEvents[0]['cabins_detail']), 'Public events must preserve cabin names but omit all labels.');
$visibleResources = (new App\ResourceService($pdo))->all();
check(!in_array('Gästekabine', array_column($visibleResources, 'name'), true), 'Custom names must not enter the permanent resource list.');
(new App\ResourceService($pdo))->reorder('cabin', $resources['cabin']);
$overlap = createBooking('2041-01-03', ['cabin_rows' => [
    ['id' => 'custom', 'name' => 'Gästekabine', 'label' => 'Andere Mannschaft'],
]]);
$overlapDetails = $service->editableOccurrence($overlap[0], $admin);
check($overlapDetails['cabins_detail'][0]['id'] === $customDetails[0]['id'],
    'Overlapping custom cabin bookings must use the same calendar column.');
$pdfRow = (new ReflectionMethod(App\CabinCalendarPdf::class, 'bookingValues'))->invoke(null, [
    'start' => new DateTimeImmutable('2041-01-03T10:00:00+01:00'),
    'end' => new DateTimeImmutable('2041-01-03T11:00:00+01:00'),
    'cabin' => 'Gästekabine', 'event' => ['title' => 'Spiel', 'cabin_label' => 'Gastverein'],
]);
check(str_contains($pdfRow[2], 'Gastverein'), 'The cabin PDF must include the cabin-specific label.');
$cabinRows[1]['label'] = 'Gäste neu';
$service->editOccurrence($cabinSeries[0], editData($cabinSeries[0], ['cabin_rows' => $cabinRows], 'all'), $admin);
check(in_array('Gäste neu', array_column($service->editableOccurrence($cabinSeries[1], $admin)['cabins_detail'], 'label'), true),
    'Series edits must preserve each cabin label.');
fails(static fn() => $service->editOccurrence($cabinSeries[0], editData($cabinSeries[0], [
    'cabin_rows' => [$cabinRows[0], $cabinRows[0]],
]), $admin), 'nur einmal');
check(count($service->editableOccurrence($cabinSeries[0], $admin)['cabins_detail']) === 2, 'Invalid edits must not remove cabin rows.');
$service->editOccurrence($cabinSeries[0], editData($cabinSeries[0], ['cabin_rows_present' => '1']), $admin);
check($service->editableOccurrence($cabinSeries[0], $admin)['cabins_detail'] === [], 'Removing every row must clear the cabins.');

$pitchRows = [
    ['id' => (string) $resources['pitch'][0], 'name' => 'pitch0'],
    ['id' => 'custom', 'name' => 'Turnierplatz'],
];
$pitchSeries = createBooking('2042-01-03', [
    'pitch_rows' => $pitchRows, 'frequency' => 'weekly', 'limit_type' => 'count', 'count' => 2,
]);
$pitchDetails = $service->editableOccurrence($pitchSeries[0], $admin);
$customPitches = array_values(array_filter($pitchDetails['resources'],
    static fn(array $resource): bool => $resource['type'] === 'pitch' && $resource['name'] === 'Turnierplatz'));
check(count($customPitches) === 1, 'The edit dialog must include the temporary pitch.');
$customPitchId = (int) $customPitches[0]['id'];
$resourceService = new App\ResourceService($pdo);
check(!in_array('Turnierplatz', array_column($resourceService->all(), 'name'), true),
    'A temporary pitch must not appear in the permanent choices.');
$resourceService->reorder('pitch', $resources['pitch']);
$pitchEvents = $service->events('2042-01-03T00:00:00+01:00', '2042-01-04T00:00:00+01:00', 'pitch', false);
check(in_array($customPitchId, array_map('intval', array_column($pitchEvents, 'resource_id')), true),
    'Temporary pitches must appear in calendar events.');
$again = createBooking('2042-01-03', ['pitch_rows' => [['id' => 'custom', 'name' => 'Turnierplatz']]]);
check($service->editableOccurrence($again[0], $admin)['resource_ids'] === [$customPitchId],
    'Bookings with the same temporary name must share a pitch.');
fails(fn() => createBooking('2042-01-04', ['pitch_rows' => [['id' => 'custom', 'name' => 'Trainerplatz']]], $actors['trainer']),
    'nur vorhandene Plätze');
fails(fn() => createBooking('2042-01-04', ['resource_ids' => [$customPitchId]], $actors['trainer']), 'nur vorhandene Plätze');
fails(fn() => createBooking('2042-01-04', ['pitch_rows' => [['id' => (string) $customPitchId, 'name' => 'Turnierplatz']]], $actors['trainer']),
    'nur vorhandene Plätze');
$trainerRequest = createBooking('2042-01-06', [], $actors['trainer'])[0];
fails(fn() => $service->editPendingRequest($trainerRequest, $requestEditData($trainerRequest, $actors['trainer'], [
    'pitch_rows' => [['id' => (string) $customPitchId, 'name' => 'Turnierplatz']],
]), $actors['trainer']), 'nur vorhandene Plätze');
check($service->editablePendingRequest($trainerRequest, $actors['trainer'])['resource_ids'] === [$resources['pitch'][0]],
    'A rejected request edit must leave the original pitch unchanged.');
fails(fn() => createBooking('2042-01-04', ['pitch_rows' => [$pitchRows[0], $pitchRows[0]]]), 'nur einmal');
fails(fn() => createBooking('2042-01-04', ['pitch_rows' => [$pitchRows[1], $pitchRows[1]]]), 'nur einmal');
fails(fn() => createBooking('2042-01-04', ['pitch_rows_present' => '1']), 'mindestens einen Platz');
check((int) $pdo->query("SELECT COUNT(*) FROM resources WHERE name = 'Trainerplatz'")->fetchColumn() === 0,
    'Rejected requests must not create temporary pitches.');
$service->editOccurrence($pitchSeries[0], editData($pitchSeries[0], [
    'pitch_rows' => [['id' => (string) $customPitchId, 'name' => 'Turnierplatz']],
], 'all'), $admin);
check($service->editableOccurrence($pitchSeries[1], $admin)['resource_ids'] === [$customPitchId],
    'A series edit must retain the selected temporary pitch.');
$resourceService->save('pitch', 'Turnierplatz');
check(in_array('Turnierplatz', array_column($resourceService->all(), 'name'), true),
    'Adding a configured pitch with the same name must promote the temporary pitch.');
createBooking('2042-01-05', ['resource_ids' => [$customPitchId]], $actors['trainer']);
$pdo->exec("INSERT INTO booking_types (code, name, color, sort_order, is_active, trainer_requestable)
    VALUES ('custom-turnier', 'Turnier', 'red-medium', 50, 1, 1)");
$legacyTournament = createBooking('2042-02-01', ['event_type' => 'custom-turnier'])[0];
$service->editOccurrence($legacyTournament, editData($legacyTournament, ['title' => 'Turnier geändert']), $admin);
check($service->editableOccurrence($legacyTournament, $admin)['event_type'] === 'custom-turnier',
    'Legacy tournament bookings must remain editable while their type is still available.');
$pdo->exec("DELETE FROM booking_types WHERE code = 'custom-turnier'");

$ownTextSeries = createBooking('2043-01-10', [
    'resource_ids' => [$resources['pitch'][0], $resources['pitch'][1]],
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 3,
], $actors['trainer']);
$service->approve($service->pendingSeriesAssignmentIds($ownTextSeries[0], $manager), $manager, [$resources['cabin'][0]]);
$ownText = [
    'structured_text' => '1', 'combined_title' => 'Neuer Hinweis', 'title' => 'Neuer Hinweis',
    'private_notes' => 'Neue Notiz',
    'original_title' => 'Original title',
    'original_team_name' => '',
    'original_private_notes' => 'Original note',
    'scope' => 'future',
];
$ownEvents = $service->events('2043-01-10', '2043-01-13', 'pitch', false, true, $actors['trainer']);
$firstEvent = array_values(array_filter($ownEvents, static fn(array $event): bool => $event['occurrence_id'] === $ownTextSeries[1]))[0];
$ownText['original_team_name'] = (string) ($firstEvent['team_name'] ?? '');
$ownText['original_opponent'] = (string) ($firstEvent['opponent'] ?? '');
check($firstEvent['can_edit_own_text'] && !array_key_exists('requested_by', $firstEvent),
    'Only the owner gets the text edit affordance, without exposing the requester ID.');
$foreignActor = ['id' => $actors['trainer']['id'] + 100000, 'role' => 'trainer'];
$foreignEvents = $service->events('2043-01-10', '2043-01-13', 'pitch', false, true, $foreignActor);
check(!array_values(array_filter($foreignEvents, static fn(array $event): bool => $event['occurrence_id'] === $ownTextSeries[1]))[0]['can_edit_own_text'],
    'Other trainers cannot edit this booking.');
fails(fn() => $service->editOwnText($ownTextSeries[1], $ownText, $foreignActor), 'nicht gefunden');
fails(fn() => $service->editOwnText($ownTextSeries[1], $ownText, $manager), 'Rechte');
fails(fn() => $service->editOwnText($trainerRequest, $ownText, $actors['trainer']), 'nicht gefunden');
check($service->editOwnText($ownTextSeries[1], $ownText, $actors['trainer']) === 2,
    'Future text edit must affect the selected and future confirmed occurrences.');
$textQuery = $pdo->prepare('SELECT title, team_name, private_notes, starts_at, ends_at FROM booking_occurrences WHERE id = ?');
$textQuery->execute([$ownTextSeries[0]]);
check($textQuery->fetch()['title'] === 'Original title', 'Earlier series occurrences must remain unchanged.');
foreach (array_slice($ownTextSeries, 1) as $id) {
    $textQuery->execute([$id]);
    $changedText = $textQuery->fetch();
    check($changedText['title'] === 'Neuer Hinweis'
        && (string) ($changedText['team_name'] ?? '') === $ownText['original_team_name']
        && $changedText['private_notes'] === 'Neue Notiz', 'Requested text must be saved immediately.');
    check(count($service->editableOccurrence($id, $manager)['resource_ids']) === 2,
        'Text edits must preserve resource assignments.');
    $seriesCabins->execute([$id, $resources['cabin'][0]]);
    check((int) $seriesCabins->fetchColumn() === 1, 'Text edits must preserve cabin assignments.');
}
fails(fn() => $service->editOwnText($ownTextSeries[1], $ownText, $actors['trainer']), 'inzwischen geändert');
$ownCabinId = $resources['cabin'][0];
$ownCabinEvent = array_values(array_filter(
    $service->events('2043-01-10', '2043-01-13', 'pitch', false, true, $actors['trainer'], true),
    static fn(array $event): bool => $event['occurrence_id'] === $ownTextSeries[1]
))[0];
check(array_column($ownCabinEvent['cabins_detail'], 'id') === [$ownCabinId],
    'Calendar events must expose cabin IDs so trainers can edit cabin labels.');
$cabinLabelQuery = $pdo->prepare('SELECT label FROM booking_cabin_assignments WHERE occurrence_id = ? AND cabin_id = ?');
$ownCabinText = [
    'structured_text' => '1', 'combined_title' => 'Neuer Hinweis', 'title' => 'Neuer Hinweis',
    'private_notes' => 'Neue Notiz',
    'original_title' => 'Neuer Hinweis', 'original_team_name' => $ownText['original_team_name'],
    'original_private_notes' => 'Neue Notiz', 'scope' => 'one',
    'cabin_labels' => [$ownCabinId => 'Heim'], 'original_cabin_labels' => [$ownCabinId => ''],
];
fails(fn() => $service->editOwnText($ownTextSeries[1], ['cabin_labels' => 'Heim'] + $ownCabinText, $actors['trainer']), 'ungültig');
fails(fn() => $service->editOwnText($ownTextSeries[1], [
    'cabin_labels' => [$ownCabinId => 'Heim'], 'original_cabin_labels' => [],
] + $ownCabinText, $actors['trainer']), 'ungültig');
fails(fn() => $service->editOwnText($ownTextSeries[1], [
    'cabin_labels' => [$ownCabinId + 100000 => 'Heim'], 'original_cabin_labels' => [$ownCabinId + 100000 => ''],
] + $ownCabinText, $actors['trainer']), 'inzwischen geändert');
fails(fn() => $service->editOwnText($ownTextSeries[1], $ownCabinText, $foreignActor), 'nicht gefunden');
$service->editOwnText($ownTextSeries[1], $ownCabinText, $actors['trainer']);
$cabinLabelQuery->execute([$ownTextSeries[1], $ownCabinId]);
check($cabinLabelQuery->fetchColumn() === 'Heim', 'Trainers must be able to edit the cabin label of their booking.');
$cabinLabelQuery->execute([$ownTextSeries[2], $ownCabinId]);
check($cabinLabelQuery->fetchColumn() === null, 'A single-occurrence cabin label edit must not touch the series.');
$textQuery->execute([$ownTextSeries[1]]);
check($textQuery->fetch()['title'] === 'Neuer Hinweis', 'Cabin label edits must keep the title.');
fails(fn() => $service->editOwnText($ownTextSeries[1], $ownCabinText, $actors['trainer']), 'inzwischen geändert');
$service->editOwnText($ownTextSeries[1], [
    'cabin_labels' => [$ownCabinId => 'Gast'], 'original_cabin_labels' => [$ownCabinId => 'Heim'], 'scope' => 'future',
] + $ownCabinText, $actors['trainer']);
foreach ([[$ownTextSeries[0], null], [$ownTextSeries[1], 'Gast'], [$ownTextSeries[2], 'Gast']] as [$id, $expected]) {
    $cabinLabelQuery->execute([$id, $ownCabinId]);
    check($cabinLabelQuery->fetchColumn() === $expected, 'Cabin label edits must follow the selected scope.');
}
$service->editOwnText($ownTextSeries[1], [
    'cabin_labels' => [$ownCabinId => '  '], 'original_cabin_labels' => [$ownCabinId => 'Gast'],
] + $ownCabinText, $actors['trainer']);
$cabinLabelQuery->execute([$ownTextSeries[1], $ownCabinId]);
check($cabinLabelQuery->fetchColumn() === null, 'Clearing a cabin label must store no label.');

$confirmedChangeData = function (int $id, string $scope = 'one', array $changes = []) use ($service, $actors): array {
    $details = $service->editableOccurrence($id, $actors['trainer'], $scope);
    $rule = $details['recurrence_rule'] ?? ['frequency' => 'none'];
    if (($rule['limit_type'] ?? '') === 'count') {
        $rule['count'] = $details['scope_counts'][$scope];
    }
    return array_replace($details, $rule, [
        'starts_at' => (new DateTimeImmutable($details['start']))->format('Y-m-d\TH:i'),
        'ends_at' => (new DateTimeImmutable($details['end']))->format('Y-m-d\TH:i'),
        'scope' => $scope,
        'combined_title' => implode(' – ', array_filter([$details['team_name'], $details['title']])),
        'original_title' => $details['title'],
        'original_team_name' => $details['team_name'] ?? '',
        'original_private_notes' => $details['private_notes'] ?? '',
        'private_notes' => $details['private_notes'] ?? '',
        'cabin_ids' => [],
    ], $changes);
};
$proposedSeries = createBooking('2044-01-10', [
    'resource_ids' => [$resources['pitch'][0], $resources['pitch'][1]],
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 3,
], $actors['trainer']);
$service->approve($service->pendingSeriesAssignmentIds($proposedSeries[0], $manager), $manager, [$resources['cabin'][0]]);
$labelProposalCabin = $pdo->prepare('UPDATE booking_cabin_assignments SET label = ? WHERE occurrence_id IN (?, ?, ?)');
$labelProposalCabin->execute(['Vertraulicher Kabinentext', ...$proposedSeries]);
$proposal = $confirmedChangeData($proposedSeries[1], 'future', [
    'starts_at' => '2044-01-11T12:00', 'ends_at' => '2044-01-11T13:30',
    'resource_ids' => [$resources['pitch'][2]], 'combined_title' => 'Sofort geändert',
    'title' => 'Sofort geändert', 'private_notes' => 'Neue sofortige Notiz',
]);
$result = $service->requestConfirmedChange($proposedSeries[1], $proposal, $actors['trainer']);
check($result['pending'], 'Changed dates and resources need approval.');
$proposedGroupQuery = $pdo->prepare('SELECT group_id FROM booking_occurrences WHERE id = ?');
$proposedGroupQuery->execute([$proposedSeries[1]]);
$proposedGroupId = (int) $proposedGroupQuery->fetchColumn();
$openRequestsWithChange = $service->requests($actors['trainer'], false, 1, 50)['items'];
$linkedOriginalRequest = array_values(array_filter(
    $openRequestsWithChange,
    static fn(array $item): bool => (int) $item['group_id'] === $proposedGroupId
));
check(count($linkedOriginalRequest) === 1
    && $linkedOriginalRequest[0]['assignment_status'] === 'confirmed',
    'Keep the original confirmed booking visible while its change request is open.');
$calendarEvents = $service->events('2044-01-11T00:00:00+01:00', '2044-01-14T00:00:00+01:00', 'pitch', false);
$groupEvents = array_values(array_filter(
    $calendarEvents,
    static fn(array $event): bool => (int) $event['group_id'] === $proposedGroupId
));
$proposalEvents = array_values(array_filter(
    $groupEvents,
    static fn(array $event): bool => $event['is_change_proposal'] ?? false
));
check(count($groupEvents) === 6 && count($proposalEvents) === 2,
    'The calendar must show the current series and both proposed occurrences together; got '
        . count($groupEvents) . ' total and ' . count($proposalEvents) . ' proposed.');
check(!str_contains(json_encode($groupEvents, JSON_THROW_ON_ERROR), 'Vertraulicher Kabinentext'),
    'Public current bookings and change proposals must not expose cabin labels.');
$loggedInGroupEvents = array_values(array_filter(
    $service->events('2044-01-11', '2044-01-14', 'pitch', false, true, $actors['trainer'], true),
    static fn(array $event): bool => (int) $event['group_id'] === $proposedGroupId
));
$loggedInProposals = array_values(array_filter($loggedInGroupEvents, static fn(array $event): bool => $event['is_change_proposal'] ?? false));
check(count($loggedInProposals) === 2
    && str_contains(json_encode($loggedInProposals, JSON_THROW_ON_ERROR), 'Vertraulicher Kabinentext'),
    'Logged-in users must see cabin labels in change proposals.');
check(
    array_reduce($proposalEvents, static fn(bool $valid, array $event): bool => $valid
        && $event['resource_id'] === $resources['pitch'][2]
        && str_contains($event['start'], 'T12:00:00')
        && $event['status'] === 'pending'
        && $event['private_notes'] === null, true),
    'Change proposal cards must show the requested resource and time without exposing internal notes.'
);
$cabinCalendarEvents = $service->events(
    '2044-01-11T00:00:00+01:00', '2044-01-14T00:00:00+01:00', 'cabin', false
);
$cabinProposalEvents = array_values(array_filter(
    $cabinCalendarEvents,
    static fn(array $event): bool => (int) $event['group_id'] === $proposedGroupId
        && ($event['is_change_proposal'] ?? false)
));
check(count($cabinProposalEvents) === 2
    && $cabinProposalEvents[0]['resource_id'] === $resources['cabin'][0],
    'The cabin calendar must show the unchanged cabin at the requested time as well.');
$beforeDecision = $service->editableOccurrence($proposedSeries[1], $manager);
check(str_contains($beforeDecision['start'], 'T10:00:00') && $beforeDecision['title'] === 'Sofort geändert'
    && $beforeDecision['private_notes'] === 'Neue sofortige Notiz'
    && count($beforeDecision['resource_ids']) === 2, 'Only text and notes change before approval.');
$changes = $service->changeRequests($manager);
$request = array_values(array_filter($changes, static fn(array $row): bool => (int) $row['occurrence_id'] === $proposedSeries[1]))[0];
check($request['scope'] === 'future' && $request['kind'] === 'change', 'Manager can see the proposal and scope.');
$proposal = $confirmedChangeData($proposedSeries[1], 'future', [
    'starts_at' => '2044-01-11T14:00', 'ends_at' => '2044-01-11T15:30',
    'resource_ids' => [$resources['pitch'][2]],
]);
$service->requestConfirmedChange($proposedSeries[1], $proposal, $actors['trainer']);
$changes = array_values(array_filter($service->changeRequests($manager), static fn(array $row): bool => (int) $row['occurrence_id'] === $proposedSeries[1]));
check(count($changes) === 1 && (int) $changes[0]['id'] === (int) $request['id'], 'A later proposal updates the open request.');
$savedProposal = $service->editableOccurrence($proposedSeries[1], $actors['trainer'], 'future');
check($savedProposal['pending_change']['payload']['starts_at'] === '2044-01-11T14:00'
    && $savedProposal['pending_change']['payload']['resource_ids'] === [$resources['pitch'][2]],
    'Reopening an outstanding request must load the current proposal.');
fails(fn() => $service->decideConfirmedChange((int) $request['id'], $actors['trainer'], true, '', $changes[0]['version']), 'Rechte');
fails(fn() => $service->decideConfirmedChange((int) $request['id'], $manager, true, '', $request['version']), 'inzwischen geändert');
$laterText = [
    'combined_title' => 'Zwischenzeitlicher Hinweis', 'private_notes' => 'Noch eine Notiz',
    'original_title' => 'Sofort geändert', 'original_team_name' => '',
    'original_private_notes' => 'Neue sofortige Notiz', 'scope' => 'one',
];
$service->editOwnText($proposedSeries[1], $laterText, $actors['trainer']);
$service->editOwnText($proposedSeries[1], [
    'combined_title' => 'Zwischenzeitlicher Hinweis', 'private_notes' => 'Noch eine Notiz',
    'original_title' => 'Zwischenzeitlicher Hinweis', 'original_team_name' => '',
    'original_private_notes' => 'Noch eine Notiz', 'scope' => 'one',
    'cabin_labels' => [$resources['cabin'][0] => 'Heim'],
    'original_cabin_labels' => [$resources['cabin'][0] => 'Vertraulicher Kabinentext'],
], $actors['trainer']);
$labelProposals = array_values(array_filter(
    $service->events('2044-01-11', '2044-01-12', 'pitch', false, true, $actors['trainer'], true),
    static fn(array $event): bool => (int) $event['group_id'] === $proposedGroupId && ($event['is_change_proposal'] ?? false)
));
check(count($labelProposals) === 1 && array_column($labelProposals[0]['cabins_detail'], 'label') === ['Heim'],
    'Change proposals must show the current cabin label.');
$service->decideConfirmedChange((int) $request['id'], $manager, true, '', $changes[0]['version']);
check(str_contains($service->editableOccurrence($proposedSeries[0], $manager)['start'], 'T10:00:00'),
    'Future approval leaves earlier occurrences unchanged.');
foreach (array_slice($proposedSeries, 1) as $id) {
    $updated = $service->editableOccurrence($id, $manager);
    $laterOccurrence = $id === $proposedSeries[1];
    check(str_contains($updated['start'], 'T14:00:00') && $updated['resource_ids'] === [$resources['pitch'][2]]
        && $updated['title'] === ($laterOccurrence ? 'Zwischenzeitlicher Hinweis' : 'Sofort geändert')
        && $updated['private_notes'] === ($laterOccurrence ? 'Noch eine Notiz' : 'Neue sofortige Notiz')
        && $updated['cabin_ids'] === [$resources['cabin'][0]], 'Approval applies the request and preserves texts and cabins.');
    check(array_column($updated['cabins_detail'], 'label') === [$laterOccurrence ? 'Heim' : 'Vertraulicher Kabinentext'],
        'Approval must keep cabin labels edited while the request was open.');
}
$cabinChange = $confirmedChangeData($proposedSeries[2], 'one', [
    'cabin_labels' => [$resources['cabin'][0] => 'Schiedsrichter'],
    'original_cabin_labels' => [$resources['cabin'][0] => 'Vertraulicher Kabinentext'],
]);
check(!$service->requestConfirmedChange($proposedSeries[2], $cabinChange, $actors['trainer'])['pending'],
    'A cabin label change alone must be saved without approval.');
check(array_column($service->editableOccurrence($proposedSeries[2], $manager)['cabins_detail'], 'label') === ['Schiedsrichter'],
    'The change request editor must save cabin labels immediately.');
fails(fn() => $service->requestConfirmedChange($proposedSeries[2], $cabinChange, $actors['trainer']), 'inzwischen geändert');

$deleteChangeSeries = createBooking('2044-02-15', [], $actors['trainer']);
$deleteChangeId = $deleteChangeSeries[0];
$service->approve(
    $service->pendingSeriesAssignmentIds($deleteChangeId, $manager),
    $manager,
    [$resources['cabin'][0]]
);
$deleteChangeData = $confirmedChangeData($deleteChangeId, 'one', [
    'starts_at' => '2044-02-15T12:00',
    'ends_at' => '2044-02-15T13:30',
]);
$service->requestConfirmedChange($deleteChangeId, $deleteChangeData, $actors['trainer']);
$deleteChangeRequest = array_values(array_filter(
    $service->changeRequests($actors['trainer']),
    static fn(array $item): bool => (int) $item['occurrence_id'] === $deleteChangeId
))[0];
fails(fn() => $service->deleteOwnChangeRequest(
    (int) $deleteChangeRequest['id'],
    $deleteChangeRequest['version'],
    $foreignActor
), 'nicht gefunden');
fails(fn() => $service->deleteOwnChangeRequest(
    (int) $deleteChangeRequest['id'],
    $deleteChangeRequest['version'],
    $manager
), 'Rechte');
$service->deleteOwnChangeRequest(
    (int) $deleteChangeRequest['id'],
    $deleteChangeRequest['version'],
    $actors['trainer']
);
$remainingChange = $pdo->prepare('SELECT COUNT(*) FROM booking_change_requests WHERE id = ?');
$remainingChange->execute([$deleteChangeRequest['id']]);
$remainingOccurrence = $pdo->prepare('SELECT status FROM booking_occurrences WHERE id = ?');
$remainingOccurrence->execute([$deleteChangeId]);
check((int) $remainingChange->fetchColumn() === 0
    && $remainingOccurrence->fetchColumn() === 'confirmed',
    'Deleting an open change request must preserve the original confirmed booking.');

$cancelSeries = createBooking('2044-02-01', [
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 2,
    'resource_ids' => [$resources['pitch'][0], $resources['pitch'][1]],
], $actors['trainer']);
$cancelId = $cancelSeries[0];
$service->approve($service->pendingSeriesAssignmentIds($cancelId, $manager), $manager, [$resources['cabin'][0]]);
$cancellation = $service->cancelOwnBooking($cancelId, $actors['trainer']);
check($cancellation['cancelled'] === 1,
    'A trainer cancellation must immediately remove exactly the selected confirmed occurrence.');
fails(fn() => $service->editableOccurrence($cancelId, $manager), 'nicht gefunden');
$cabinsLeft = $pdo->prepare('SELECT COUNT(*) FROM booking_cabin_assignments WHERE occurrence_id = ?');
$cabinsLeft->execute([$cancelId]);
check((int) $cabinsLeft->fetchColumn() === 0, 'Cancellation removes all cabins for the cancelled occurrence.');
check(count($service->editableOccurrence($cancelSeries[1], $manager)['resource_ids']) === 2,
    'Cancellation must not remove other series occurrences.');

$staleId = createBooking('2044-03-01', [], $actors['trainer'])[0];
$service->approve($service->pendingSeriesAssignmentIds($staleId, $manager), $manager);
$staleProposal = $confirmedChangeData($staleId, 'one', [
    'starts_at' => '2044-03-01T12:00', 'ends_at' => '2044-03-01T13:30',
]);
$service->requestConfirmedChange($staleId, $staleProposal, $actors['trainer']);
$staleRequest = array_values(array_filter($service->changeRequests($manager), static fn(array $row): bool => (int) $row['occurrence_id'] === $staleId))[0];
$service->editOccurrence($staleId, editData($staleId, [
    'starts_at' => '2044-03-01T16:00', 'ends_at' => '2044-03-01T17:30',
]), $manager);
fails(fn() => $service->decideConfirmedChange((int) $staleRequest['id'], $manager, true, '', $staleRequest['version']), 'inzwischen geändert');
$service->decideConfirmedChange((int) $staleRequest['id'], $manager, false, 'Nicht möglich', $staleRequest['version']);
check(str_contains($service->editableOccurrence($staleId, $manager)['start'], 'T16:00:00'),
    'Rejecting a stale request must not affect the current booking.');
fails(fn() => $service->requestConfirmedChange($staleId, $staleProposal, $foreignActor), 'nicht gefunden');

$allSeries = createBooking('2044-04-01', [
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 2,
], $actors['trainer']);
$service->approve($service->pendingSeriesAssignmentIds($allSeries[0], $manager), $manager, [$resources['cabin'][1]]);
$allProposal = $confirmedChangeData($allSeries[0], 'all', [
    'count' => 4, 'event_type' => 'match', 'game_start_time' => '10:30',
]);
$service->requestConfirmedChange($allSeries[0], $allProposal, $actors['trainer']);
$allRequest = array_values(array_filter($service->changeRequests($manager), static fn(array $row): bool => (int) $row['occurrence_id'] === $allSeries[0]))[0];
check($allRequest['payload']['game_start_time'] === '10:30',
    'Preserve the editable HH:MM format in a pending game-start change.');
$service->decideConfirmedChange((int) $allRequest['id'], $manager, true, '', $allRequest['version']);
$allDetails = $service->editableOccurrence($allSeries[0], $manager);
check($allDetails['scope_counts']['all'] === 4 && $allDetails['event_type'] === 'match'
    && $allDetails['game_start_time'] === '10:30:00',
    'All-scope approval must regenerate the requested series and change its type.');
$seriesQuery = $pdo->prepare('SELECT id FROM booking_occurrences WHERE group_id = (SELECT group_id FROM booking_occurrences WHERE id = ?) ORDER BY occurrence_no');
$seriesQuery->execute([$allSeries[0]]);
foreach (array_map('intval', $seriesQuery->fetchAll(PDO::FETCH_COLUMN)) as $id) {
    check($service->editableOccurrence($id, $manager)['cabin_ids'] === [$resources['cabin'][1]],
        'Regenerated series occurrences inherit the existing cabin.');
}

$singleId = createBooking('2044-05-01', [], $actors['trainer'])[0];
$service->approve($service->pendingSeriesAssignmentIds($singleId, $manager), $manager);
$textOnly = $confirmedChangeData($singleId, 'one', ['title' => 'Nur Text', 'combined_title' => 'Nur Text']);
check(!$service->requestConfirmedChange($singleId, $textOnly, $actors['trainer'])['pending'],
    'A text-only edit must not create a request.');
check($service->editableOccurrence($singleId, $manager)['title'] === 'Nur Text', 'Text-only edits save immediately.');
$rejectedProposal = $confirmedChangeData($singleId, 'one', [
    'starts_at' => '2044-05-01T12:00', 'ends_at' => '2044-05-01T13:30',
]);
$service->requestConfirmedChange($singleId, $rejectedProposal, $actors['trainer']);
$rejected = array_values(array_filter($service->changeRequests($manager), static fn(array $row): bool => (int) $row['occurrence_id'] === $singleId))[0];
fails(fn() => $service->decideConfirmedChange((int) $rejected['id'], $manager, false, '', $rejected['version']), 'Begründung');
$service->decideConfirmedChange((int) $rejected['id'], $manager, false, 'Nicht möglich', $rejected['version']);
check(str_contains($service->editableOccurrence($singleId, $manager)['start'], 'T10:00:00'),
    'Rejection must leave the booking unchanged.');

$partlyConfirmed = createBooking('2044-06-01', [
    'frequency' => 'daily', 'limit_type' => 'count', 'count' => 3,
], $actors['trainer']);
$pendingAssignments = $service->pendingSeriesAssignmentIds($partlyConfirmed[0], $manager);
$service->approve([$pendingAssignments[0], $pendingAssignments[1]], $manager);
$pendingBefore = $service->editablePendingRequest($partlyConfirmed[2], $actors['trainer']);
$partialChange = $confirmedChangeData($partlyConfirmed[0], 'all', [
    'starts_at' => '2044-06-01T12:00', 'ends_at' => '2044-06-01T13:30',
]);
$service->requestConfirmedChange($partlyConfirmed[0], $partialChange, $actors['trainer']);
$partialRequest = array_values(array_filter($service->changeRequests($manager), static fn(array $row): bool => (int) $row['occurrence_id'] === $partlyConfirmed[0]))[0];
$service->decideConfirmedChange((int) $partialRequest['id'], $manager, true, '', $partialRequest['version']);
$pendingAfter = $service->editablePendingRequest($partlyConfirmed[2], $actors['trainer']);
check($pendingAfter['start'] === $pendingBefore['start'] && $pendingAfter['resource_ids'] === $pendingBefore['resource_ids'],
    'Approval of confirmed series occurrences must preserve pending occurrences.');
check($service->editableOccurrence($partlyConfirmed[0], $manager)['scope_counts']['all'] === 2,
    'Confirmed occurrences must be separated from undecided occurrences.');

$teamService = new App\TeamService($pdo);
$originalTeamId = $teamService->save(null, 'SpielPlus Original', true, [$actors['trainer']['id']]);
$proposedTeamId = $teamService->save(null, 'SpielPlus Neu', true, [$actors['trainer']['id']]);
$matchChangeId = createBooking('2044-07-01', [
    'event_type' => 'match', 'team_id' => (string) $originalTeamId,
    'opponent' => 'Alter Gegner', 'game_start_time' => '10:30',
], $actors['trainer'])[0];
$service->approve($service->pendingSeriesAssignmentIds($matchChangeId, $manager), $manager);
$matchDetails = $service->editableOccurrence($matchChangeId, $actors['trainer']);
$matchChange = $confirmedChangeData($matchChangeId, 'one', [
    'event_type' => 'match', 'game_start_time' => '10:30',
    'opponent' => 'Neuer Gegner', 'original_opponent' => 'Alter Gegner',
    'title' => $matchDetails['title'], 'structured_text' => '1',
]);
$matchChangeResult = $service->requestConfirmedChange($matchChangeId, $matchChange, $actors['trainer']);
$matchRequests = array_values(array_filter(
    $service->changeRequests($manager),
    static fn(array $item): bool => (int) $item['occurrence_id'] === $matchChangeId
));
$matchAfterRequest = $service->editableOccurrence($matchChangeId, $manager);
check($matchChangeResult['pending'] && count($matchRequests) === 1,
    'Changing a match opponent must create a manager approval request. pending='
        . (int) $matchChangeResult['pending'] . ', requests=' . count($matchRequests)
        . ', current_team=' . (string) $matchAfterRequest['team_name']
        . ', current_opponent=' . (string) $matchAfterRequest['opponent']);
check($matchAfterRequest['team_name'] === 'SpielPlus Original' && $matchAfterRequest['opponent'] === 'Alter Gegner',
    'A proposed opponent must remain unapplied until approved.');
check(($matchRequests[0]['payload']['opponent'] ?? null) === 'Neuer Gegner',
    'The pending change request must retain its proposed opponent.');
$opponentProposalEvent = array_values(array_filter(
    $service->events('2044-07-01T00:00', '2044-07-02T00:00', 'pitch', false, false, $manager),
    static fn(array $event): bool => ($event['is_change_proposal'] ?? false)
        && (int) $event['occurrence_id'] === $matchChangeId
))[0] ?? null;
check($opponentProposalEvent !== null && $opponentProposalEvent['opponent'] === 'Neuer Gegner',
    'The calendar proposal must show the requested opponent, not the current value.');
$service->decideConfirmedChange(
    (int) $matchRequests[0]['id'], $manager, true, '', $matchRequests[0]['version']
);
$matchAfterApproval = $service->editableOccurrence($matchChangeId, $manager);
check($matchAfterApproval['team_name'] === 'SpielPlus Original'
    && $matchAfterApproval['opponent'] === 'Neuer Gegner',
    'Approval must apply the proposed opponent while preserving the original team.');
$matchDetails = $service->editableOccurrence($matchChangeId, $actors['trainer']);
$teamChange = $confirmedChangeData($matchChangeId, 'one', [
    'event_type' => 'match', 'team_id' => (string) $proposedTeamId, 'team_name' => 'SpielPlus Neu',
    'opponent' => 'Neuer Gegner', 'original_opponent' => 'Neuer Gegner',
    'game_start_time' => '10:30', 'title' => $matchDetails['title'],
    'combined_title' => 'SpielPlus Neu – ' . $matchDetails['title'], 'structured_text' => '1',
]);
$teamChangeResult = $service->requestConfirmedChange($matchChangeId, $teamChange, $actors['trainer']);
$teamRequests = array_values(array_filter(
    $service->changeRequests($manager),
    static fn(array $item): bool => (int) $item['occurrence_id'] === $matchChangeId
));
check($teamChangeResult['pending'] && count($teamRequests) === 1,
    'Changing a match team must create a manager approval request.');
check($service->editableOccurrence($matchChangeId, $manager)['team_name'] === 'SpielPlus Original'
    && ($teamRequests[0]['payload']['team_name'] ?? null) === 'SpielPlus Neu',
    'A proposed team must remain unapplied and be included in the pending payload.');
$teamProposalEvent = array_values(array_filter(
    $service->events('2044-07-01T00:00', '2044-07-02T00:00', 'pitch', false, false, $manager),
    static fn(array $event): bool => ($event['is_change_proposal'] ?? false)
        && (int) $event['occurrence_id'] === $matchChangeId
))[0] ?? null;
check($teamProposalEvent !== null && $teamProposalEvent['team_name'] === 'SpielPlus Neu',
    'The calendar proposal must show the requested team, not the current value.');
$service->decideConfirmedChange(
    (int) $teamRequests[0]['id'], $manager, true, '', $teamRequests[0]['version']
);
$matchAfterTeamApproval = $service->editableOccurrence($matchChangeId, $manager);
check($matchAfterTeamApproval['team_name'] === 'SpielPlus Neu'
    && $matchAfterTeamApproval['opponent'] === 'Neuer Gegner',
    'Approval must apply the proposed team and preserve the current opponent.');
$clearOpponentDetails = $service->editableOccurrence($matchChangeId, $actors['trainer']);
$clearOpponent = $confirmedChangeData($matchChangeId, 'one', [
    'event_type' => 'match', 'team_id' => 'existing', 'team_name' => 'SpielPlus Neu',
    'opponent' => '', 'original_opponent' => 'Neuer Gegner',
    'game_start_time' => '10:30', 'title' => $clearOpponentDetails['title'],
    'combined_title' => 'SpielPlus Neu – ' . $clearOpponentDetails['title'], 'structured_text' => '1',
]);
$clearOpponentResult = $service->requestConfirmedChange($matchChangeId, $clearOpponent, $actors['trainer']);
$clearOpponentRequest = array_values(array_filter(
    $service->changeRequests($manager),
    static fn(array $item): bool => (int) $item['occurrence_id'] === $matchChangeId
))[0];
check($clearOpponentResult['pending']
    && array_key_exists('opponent', $clearOpponentRequest['payload'])
    && $clearOpponentRequest['payload']['opponent'] === null,
    'Clearing the opponent must be stored as an explicit null proposal.');
$service->decideConfirmedChange(
    (int) $clearOpponentRequest['id'], $manager, true, '', $clearOpponentRequest['version']
);
check($service->editableOccurrence($matchChangeId, $manager)['opponent'] === null,
    'Approval must apply a requested opponent removal.');
$cancelRequestOccurrence = createBooking('2044-08-01', [
    'event_type' => 'match', 'team_id' => (string) $originalTeamId,
    'opponent' => 'Stornierungsgegner', 'game_start_time' => '10:30',
], $actors['trainer'])[0];
$service->approve($service->pendingSeriesAssignmentIds($cancelRequestOccurrence, $manager), $manager);
$cancelRequestResult = $service->cancelOwnBooking($cancelRequestOccurrence, $actors['trainer']);
$cancelRequests = array_values(array_filter(
    $service->changeRequests($manager),
    static fn(array $item): bool => (int) $item['occurrence_id'] === $cancelRequestOccurrence
));
check(($cancelRequestResult['pending'] ?? false) && count($cancelRequests) === 1
    && $cancelRequests[0]['kind'] === 'cancel',
    'Trainer game cancellations must create a manager approval request.');
check($service->editableOccurrence($cancelRequestOccurrence, $manager)['opponent'] === 'Stornierungsgegner',
    'The game must remain booked until its cancellation request is approved.');
$service->decideConfirmedChange(
    (int) $cancelRequests[0]['id'], $manager, false, 'Spiel findet statt', $cancelRequests[0]['version']
);
$remainingRejectedBooking = $pdo->prepare('SELECT COUNT(*) FROM booking_occurrences WHERE id = ?');
$remainingRejectedBooking->execute([$cancelRequestOccurrence]);
check((int) $remainingRejectedBooking->fetchColumn() === 1,
    'Rejecting a game cancellation request must preserve the booking.');
$pdo->prepare(
    'UPDATE users SET email = :email, booking_notifications_enabled = 1 WHERE id = :id'
)->execute(['email' => 'trainer-cancellation@example.test', 'id' => $actors['trainer']['id']]);
$approvedCancelOccurrence = createBooking('2044-08-02', [
    'event_type' => 'match', 'team_id' => (string) $originalTeamId,
    'opponent' => 'Freigabegegner', 'game_start_time' => '10:30',
], $actors['trainer'])[0];
$service->approve($service->pendingSeriesAssignmentIds($approvedCancelOccurrence, $manager), $manager);
$service->cancelOwnBooking($approvedCancelOccurrence, $actors['trainer']);
$approvedCancelRequest = array_values(array_filter(
    $service->changeRequests($manager),
    static fn(array $item): bool => (int) $item['occurrence_id'] === $approvedCancelOccurrence
))[0];
$service->decideConfirmedChange(
    (int) $approvedCancelRequest['id'], $manager, true, '', $approvedCancelRequest['version']
);
$remainingCancelledBooking = $pdo->prepare('SELECT COUNT(*) FROM booking_occurrences WHERE id = ?');
$remainingCancelledBooking->execute([$approvedCancelOccurrence]);
check((int) $remainingCancelledBooking->fetchColumn() === 0,
    'Approving a game cancellation request must remove the booking.');
$cancelApprovalNotice = $pdo->prepare(
    "SELECT target_occurrence_id FROM booking_notifications
     WHERE recipient_id = :recipient_id AND heading = 'Stornierungsanfrage freigegeben'
     ORDER BY id DESC LIMIT 1"
);
$cancelApprovalNotice->execute(['recipient_id' => $actors['trainer']['id']]);
$cancelApprovalNoticeRow = $cancelApprovalNotice->fetch(PDO::FETCH_ASSOC);
check($cancelApprovalNoticeRow !== false && $cancelApprovalNoticeRow['target_occurrence_id'] === null,
    'Approval notifications for deleted games must not reference the removed occurrence.');

echo "Full booking editing checks passed.\n";
