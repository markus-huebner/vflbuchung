<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

final class BookingService
{
    private BookingTypeService $bookingTypes;
    private BookingNotificationService $notifications;
    private SpielplusNotificationService $spielplusNotifications;
    private bool $pushNotificationsEnabled = true;

    public function __construct(
        private readonly PDO $pdo,
        Mailer $mailer,
        private readonly Config $config,
        ?BookingTypeService $bookingTypes = null
    ) {
        $this->bookingTypes = $bookingTypes ?? new BookingTypeService($pdo);
        $this->notifications = new BookingNotificationService($pdo, $mailer, $config);
        $this->spielplusNotifications = new SpielplusNotificationService($pdo, $mailer);
    }

    public function withoutPushNotifications(callable $operation): mixed
    {
        $previous = $this->pushNotificationsEnabled;
        $this->pushNotificationsEnabled = false;
        try {
            return $operation();
        } finally {
            $this->pushNotificationsEnabled = $previous;
        }
    }

    public function create(array $data, array $actor, ?array &$timings = null): array
    {
        $data = $this->applyTeamSelection($data, $actor);
        $phaseStart = hrtime(true);
        [
            'resource_mode' => $resourceMode, 'resource_ids' => $resourceIds, 'pitch_rows' => $pitchRows,
            'cabin_ids' => $cabinIds, 'cabin_rows' => $cabinRows, 'start' => $start, 'end' => $end,
            'rule' => $recurrenceRule, 'details' => $groupData,
        ] = $this->validateBookingInput($data, $actor);
        $isTrainer = $actor['role'] === 'trainer';
        $occurrences = Recurrence::generate($start, $end, $recurrenceRule);

        $status = $isTrainer ? 'pending' : 'confirmed';
        if ($timings !== null) {
            $timings['validation'] = (hrtime(true) - $phaseStart) / 1e6;
        }

        $phaseStart = hrtime(true);
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            if ($resourceMode === 'pitch') {
                $resourceIds = $this->resolvePitchRows($pitchRows);
            }
            $cabinLabels = $this->resolveCabinRows($cabinRows);
            $cabinIds = array_keys($cabinLabels);
            $this->lockResources(array_merge($resourceIds, $cabinIds));
            $lockedResources = $this->loadActiveResources($resourceIds, true);
            $lockedResourceTypes = array_values(array_unique(array_column($lockedResources, 'type')));
            if (count($lockedResourceTypes) !== 1 || $lockedResourceTypes[0] !== $resourceMode) {
                throw new RuntimeException('Die Ressource wurde während der Buchung geändert. Bitte versuche es erneut.');
            }
            $this->ensureTrainerPitchChoices($lockedResources, $actor);
            if ($cabinIds !== []) {
                $this->loadActiveResources($cabinIds, true);
            }
            $insertGroup = $this->pdo->prepare(
                'INSERT INTO booking_groups (created_by, requested_by, recurrence_rule, recurrence_until)
                 VALUES (:created_by, :requested_by, :recurrence_rule, :recurrence_until)'
            );
            $insertGroup->execute([
                'created_by' => $actor['id'],
                'requested_by' => $isTrainer ? $actor['id'] : null,
                'recurrence_rule' => $recurrenceRule === null ? null : json_encode($recurrenceRule, JSON_THROW_ON_ERROR),
                'recurrence_until' => $recurrenceRule !== null && $recurrenceRule['limit_type'] === 'until'
                    ? $recurrenceRule['until']
                    : null,
            ]);
            $groupId = (int) $this->pdo->lastInsertId();

            $insertOccurrence = $this->pdo->prepare(
                'INSERT INTO booking_occurrences
                    (group_id, occurrence_no, event_type, title, team_name, opponent,
                     game_start_time, private_notes,
                     starts_at, ends_at, status)
                 VALUES
                    (:group_id, :occurrence_no, :event_type, :title, :team_name, :opponent,
                     :game_start_time, :private_notes,
                     :starts_at, :ends_at, :status)'
            );
            $insertAssignment = $this->pdo->prepare(
                'INSERT INTO booking_resource_assignments (occurrence_id, resource_id, status)
                 VALUES (:occurrence_id, :resource_id, :status)'
            );
            $insertCabin = $this->pdo->prepare(
                'INSERT INTO booking_cabin_assignments (occurrence_id, cabin_id, label)
                 VALUES (:occurrence_id, :cabin_id, :label)'
            );
            $occurrenceNo = 0;
            $firstOccurrenceId = 0;
            $createdOccurrenceIds = [];
            $futureOccurrenceIds = [];
            $notificationNow = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            foreach ($occurrences as $occurrence) {
                $startsAt = Recurrence::toDatabase($occurrence['start']);
                $endsAt = Recurrence::toDatabase($occurrence['end']);
                $insertOccurrence->execute($groupData + [
                    'group_id' => $groupId,
                    'occurrence_no' => $occurrenceNo++,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'status' => $status,
                ]);
                $occurrenceId = (int) $this->pdo->lastInsertId();
                $createdOccurrenceIds[] = $occurrenceId;
                if ($firstOccurrenceId === 0) {
                    $firstOccurrenceId = $occurrenceId;
                }
                if ($occurrence['start'] > $notificationNow) {
                    $futureOccurrenceIds[] = $occurrenceId;
                }

                foreach ($resourceIds as $resourceId) {
                    $insertAssignment->execute([
                        'occurrence_id' => $occurrenceId,
                        'resource_id' => $resourceId,
                        'status' => $status,
                    ]);
                }
                foreach ($cabinIds as $cabinId) {
                    $insertCabin->execute([
                        'occurrence_id' => $occurrenceId,
                        'cabin_id' => $cabinId,
                        'label' => $cabinLabels[$cabinId],
                    ]);
                }
            }

            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        if ($timings !== null) {
            $timings['storage'] = (hrtime(true) - $phaseStart) / 1e6;
        }
        $phaseStart = hrtime(true);
        $mailErrors = [];
        if ($futureOccurrenceIds !== []) {
            $firstFutureId = $futureOccurrenceIds[0];
            $details = $this->requestNotificationDetails($firstFutureId);
            if ($details !== null) {
                $details = $this->notificationSeriesDetails($details, count($futureOccurrenceIds));
                $mailErrors = $isTrainer
                    ? $this->notifyApprovers('created', $firstFutureId, $details)
                    : $this->notifyTeamTrainers(
                        $details,
                        'Neuer Termin angelegt',
                        $this->bookingNoticeBody($details, 'Ein Termin wurde für deine Mannschaft angelegt.'),
                        (string) $details['starts_at'],
                        $firstFutureId
                    );
            }
        }
        if (in_array($actor['role'], ['admin', 'manager'], true) && ($data['spielplus_create'] ?? '') === '1') {
            foreach ($occurrences as $index => $occurrence) {
                try {
                    $this->spielplusNotifications->enqueueCreation(
                        $groupData + [
                            'starts_at' => Recurrence::toDatabase($occurrence['start']),
                        ],
                        ($data['official_referee'] ?? '') === '1',
                        $createdOccurrenceIds[$index]
                    );
                } catch (Throwable $exception) {
                    $mailErrors[] = 'SpielPlus-Mail konnte nicht vorgemerkt werden: ' . $exception->getMessage();
                }
            }
        }
        if ($timings !== null) {
            $timings['notifications'] = (hrtime(true) - $phaseStart) / 1e6;
        }

        return [
            'group_id' => $groupId,
            'occurrence_id' => $firstOccurrenceId,
            'occurrence_count' => count($occurrences),
            'mail_errors' => $mailErrors,
        ];
    }

    private function applyTeamSelection(array $data, array $actor, ?array $target = null): array
    {
        $teamService = new TeamService($this->pdo);
        $teams = $actor['role'] === 'trainer'
            ? array_values(array_filter(
                $teamService->forUser((int) $actor['id']),
                static fn(array $team): bool => (bool) $team['is_active']
            ))
            : $teamService->all();
        $required = $actor['role'] === 'trainer' && $teams !== []
            && in_array($data['event_type'] ?? '', ['training', 'match', 'turnier', 'bus'], true)
            && ($target === null || !empty($target['team_name']));
        if (!array_key_exists('team_id', $data)) {
            if ($target !== null || !$required) {
                return $data;
            }
            if (count($teams) === 1) {
                $data['team_name'] = $teams[0]['name'];
                return $data;
            }
            throw new RuntimeException('Bitte wähle eine deiner aktiven Mannschaften aus.');
        }
        if ($data['team_id'] === 'existing' && $target !== null && !empty($target['team_name'])) {
            $data['team_name'] = $target['team_name'];
            return $data;
        }
        if ($data['team_id'] === '') {
            if ($required) {
                throw new RuntimeException('Bitte wähle eine deiner aktiven Mannschaften aus.');
            }
            $data['team_name'] = null;
            return $data;
        }
        $selectedId = filter_var($data['team_id'], FILTER_VALIDATE_INT);
        foreach ($teams as $team) {
            if ((int) $team['id'] === $selectedId) {
                $data['team_name'] = $team['name'];
                return $data;
            }
        }
        throw new RuntimeException($required
            ? 'Bitte wähle eine deiner aktiven Mannschaften aus.'
            : 'Bitte wähle eine gültige aktive Mannschaft aus.');
    }

    public function events(
        string $startValue,
        string $endValue,
        string $resourceType,
        bool $includePrivate,
        bool $includeNotes = false,
        ?array $actor = null,
        bool $includeCabinTexts = false,
        ?int $focusRejectedOccurrenceId = null
    ): array
    {
        if (!in_array($resourceType, ['pitch', 'bus', 'cabin'], true)) {
            throw new RuntimeException('Kalenderansicht ungültig.');
        }

        $start = Recurrence::toDatabase(Recurrence::parseDateTime($startValue));
        $end = Recurrence::toDatabase(Recurrence::parseDateTime($endValue));
        if ($focusRejectedOccurrenceId !== null) {
            if ($actor === null || $resourceType === 'cabin'
                || $this->requestLinkDetails($focusRejectedOccurrenceId, $actor) === null) {
                throw new RuntimeException('Die Buchungsanfrage wurde nicht gefunden.');
            }
        }
        $detailFields = ", a.status AS status, o.status AS occurrence_status, g.recurrence_rule, g.requested_by,
               (SELECT requester.email FROM users requester WHERE requester.id = g.requested_by) AS requester_email,
               (SELECT GROUP_CONCAT(r2.name ORDER BY r2.sort_order, r2.id SEPARATOR ', ')
                FROM booking_resource_assignments a2
                JOIN resources r2 ON r2.id = a2.resource_id
                WHERE a2.occurrence_id = o.id AND a2.status IN ('confirmed', 'pending')) AS resource_names";
        $privateFields = $includePrivate || $includeNotes ? ', o.private_notes' : ', NULL AS private_notes';
        $privateFields .= $includePrivate
            ? ", (SELECT GROUP_CONCAT(bca.cabin_id ORDER BY c.name)
                FROM booking_cabin_assignments bca
                JOIN resources c ON c.id = bca.cabin_id
                WHERE bca.occurrence_id = o.id) AS cabin_ids_raw"
            : ', NULL AS cabin_ids_raw';
        if ($resourceType === 'cabin') {
            $sql = "SELECT a.id AS assignment_id, o.id AS occurrence_id, g.id AS group_id,
                           r.id AS resource_id, r.name AS resource_name, rc.code AS resource_type,
                           o.event_type, o.title, o.team_name, o.opponent, o.game_start_time,
                           o.starts_at, o.ends_at{$detailFields}{$privateFields},
                           NULL AS parent_resource_name, NULL AS cabin_id, 0 AS is_attached_cabin,
                           NULL AS cabins, NULL AS cabin_label
                    FROM booking_resource_assignments a
                    JOIN booking_occurrences o ON o.id = a.occurrence_id
                    JOIN booking_groups g ON g.id = o.group_id
                    JOIN resources r ON r.id = a.resource_id
                    JOIN resource_categories rc ON rc.id = r.category_id AND rc.code = 'cabin'
                    WHERE a.status IN ('confirmed', 'pending') AND o.status IN ('confirmed', 'pending')
                      AND o.starts_at < :direct_range_end AND o.ends_at > :direct_range_start
                    UNION ALL
                    SELECT a.id AS assignment_id, o.id AS occurrence_id, g.id AS group_id,
                           c.id AS resource_id, c.name AS resource_name, cc.code AS resource_type,
                           o.event_type, o.title, o.team_name, o.opponent, o.game_start_time,
                           o.starts_at, o.ends_at{$detailFields}{$privateFields},
                           NULL AS parent_resource_name, c.id AS cabin_id, 1 AS is_attached_cabin,
                           c.name AS cabins, bca.label AS cabin_label
                    FROM booking_cabin_assignments bca
                    JOIN booking_occurrences o ON o.id = bca.occurrence_id
                    JOIN (
                        SELECT a.occurrence_id,
                               COALESCE(MIN(CASE WHEN a.status = 'confirmed' THEN a.id END), MIN(a.id)) AS assignment_id
                        FROM booking_resource_assignments a
                        JOIN resources p ON p.id = a.resource_id
                        JOIN resource_categories pc ON pc.id = p.category_id AND pc.code = 'pitch'
                        WHERE a.status IN ('confirmed', 'pending')
                        GROUP BY a.occurrence_id
                    ) pitch_assignment ON pitch_assignment.occurrence_id = o.id
                    JOIN booking_resource_assignments a ON a.id = pitch_assignment.assignment_id
                    JOIN booking_groups g ON g.id = o.group_id
                    JOIN resources p ON p.id = a.resource_id
                    JOIN resources c ON c.id = bca.cabin_id
                    JOIN resource_categories cc ON cc.id = c.category_id AND cc.code = 'cabin'
                    WHERE a.status IN ('confirmed', 'pending') AND o.status IN ('confirmed', 'pending')
                      AND o.starts_at < :attached_range_end AND o.ends_at > :attached_range_start
                    ORDER BY starts_at, resource_name";
            $statement = $this->pdo->prepare($sql);
            $statement->execute([
                'direct_range_start' => $start,
                'direct_range_end' => $end,
                'attached_range_start' => $start,
                'attached_range_end' => $end,
            ]);
        } else {
            $statement = $this->pdo->prepare(
                "SELECT a.id AS assignment_id, o.id AS occurrence_id, g.id AS group_id,
                        r.id AS resource_id, r.name AS resource_name, rc.code AS resource_type,
                        o.event_type, o.title, o.team_name, o.opponent, o.game_start_time,
                        o.starts_at, o.ends_at{$detailFields}{$privateFields},
                        NULL AS parent_resource_name, NULL AS cabin_id, 0 AS is_attached_cabin,
                        (SELECT GROUP_CONCAT(c.name ORDER BY c.name SEPARATOR ', ')
                         FROM booking_cabin_assignments bca
                         JOIN resources c ON c.id = bca.cabin_id
                         WHERE bca.occurrence_id = o.id) AS cabins, NULL AS cabin_label
                 FROM booking_resource_assignments a
                 JOIN booking_occurrences o ON o.id = a.occurrence_id
                 JOIN booking_groups g ON g.id = o.group_id
                 JOIN resources r ON r.id = a.resource_id
                 JOIN resource_categories rc ON rc.id = r.category_id
                 WHERE ((a.status IN ('confirmed', 'pending') AND o.status IN ('confirmed', 'pending'))"
                    . ($focusRejectedOccurrenceId === null
                        ? '' : " OR (o.id = :focus_occurrence_id AND a.status = 'rejected')") . ")
                   AND rc.code = :resource_type
                   AND o.starts_at < :range_end
                   AND o.ends_at > :range_start
                 ORDER BY o.starts_at, r.name"
            );
            $parameters = [
                'resource_type' => $resourceType,
                'range_start' => $start,
                'range_end' => $end,
            ];
            if ($focusRejectedOccurrenceId !== null) {
                $parameters['focus_occurrence_id'] = $focusRejectedOccurrenceId;
            }
            $statement->execute($parameters);
        }
        $timezone = new DateTimeZone('Europe/Berlin');

        $typesByCode = array_column($this->bookingTypes->all(), null, 'code');
        $events = array_map(static function (array $row) use ($timezone, $typesByCode, $actor): array {
            $type = $typesByCode[$row['event_type']] ?? null;
            $row['event_type_name'] = $type['name'] ?? ($row['event_type'] === 'bus' ? 'Fahrzeug' : $row['event_type']);
            $row['event_type_color'] = $type['color_hex'] ?? BookingTypeService::palette()['violet-light']['hex'];
            $row['event_type_text_color'] = $type['text_hex'] ?? BookingTypeService::palette()['violet-light']['text_hex'];
            $row['start'] = Recurrence::fromDatabase($row['starts_at'])->setTimezone($timezone)->format(DATE_ATOM);
            $row['end'] = Recurrence::fromDatabase($row['ends_at'])->setTimezone($timezone)->format(DATE_ATOM);
            unset($row['starts_at'], $row['ends_at']);
            $row['resource_id'] = (int) $row['resource_id'];
            $row['assignment_id'] = (int) $row['assignment_id'];
            $row['occurrence_id'] = (int) $row['occurrence_id'];
            $row['group_id'] = (int) $row['group_id'];
            $row['is_attached_cabin'] = (bool) $row['is_attached_cabin'];
            $row['cabin_id'] = $row['cabin_id'] === null ? null : (int) $row['cabin_id'];
            $row['cabin_ids'] = $row['cabin_ids_raw'] === null
                ? []
                : array_map('intval', explode(',', $row['cabin_ids_raw']));
            unset($row['cabin_ids_raw']);
            $row['recurrence_rule'] = $row['recurrence_rule'] === null
                ? null : json_decode($row['recurrence_rule'], true, 512, JSON_THROW_ON_ERROR);
            $row['can_edit_own_text'] = ($actor['role'] ?? '') === 'trainer'
                && $row['requested_by'] !== null && (int) $row['requested_by'] === (int) $actor['id']
                && $row['occurrence_status'] === 'confirmed' && $row['status'] === 'confirmed';
            $row['cancel_sends_mail'] = in_array($actor['role'] ?? '', ['admin', 'manager'], true)
                && trim((string) ($row['requester_email'] ?? '')) !== '';
            unset($row['requester_email']);
            unset($row['requested_by']);
            $row['display_title'] = self::publicTitle($row);

            return $row;
        }, $statement->fetchAll());
        $occurrenceIds = array_values(array_unique(array_column($events, 'occurrence_id')));
        $cabinsByOccurrence = [];
        if ($includeCabinTexts && $occurrenceIds !== []) {
            $placeholders = implode(',', array_fill(0, count($occurrenceIds), '?'));
            $cabins = $this->pdo->prepare(
                'SELECT bca.occurrence_id, bca.cabin_id, c.name, bca.label
                 FROM booking_cabin_assignments bca
                 JOIN resources c ON c.id = bca.cabin_id
                 WHERE bca.occurrence_id IN (' . $placeholders . ')
                 ORDER BY c.name, c.id'
            );
            $cabins->execute($occurrenceIds);
            foreach ($cabins->fetchAll() as $cabin) {
                $cabinsByOccurrence[(int) $cabin['occurrence_id']][] = [
                    'id' => (int) $cabin['cabin_id'], 'name' => $cabin['name'], 'label' => $cabin['label'],
                ];
            }
        }
        foreach ($events as &$event) {
            if ($includeCabinTexts) {
                $event['cabins_detail'] = $cabinsByOccurrence[$event['occurrence_id']] ?? [];
            } else {
                $event['cabin_label'] = null;
            }
        }
        unset($event);
        $proposals = $this->changeProposalEvents($start, $end, $resourceType, $typesByCode);
        if (!$includeCabinTexts) {
            foreach ($proposals as &$proposal) {
                unset($proposal['cabins_detail']);
                $proposal['cabin_label'] = null;
            }
            unset($proposal);
        }
        return array_merge($events, $proposals);
    }

    private function changeProposalEvents(
        string $rangeStart,
        string $rangeEnd,
        string $resourceType,
        array $typesByCode
    ): array {
        $requests = $this->pdo->query(
            "SELECT cr.id, cr.occurrence_id, cr.payload, cr.snapshot,
                    o.title, o.team_name, o.opponent
             FROM booking_change_requests cr
             JOIN booking_occurrences o ON o.id = cr.occurrence_id
             WHERE cr.kind = 'change' AND cr.status = 'pending'"
        )->fetchAll();
        $events = [];
        foreach ($requests as $request) {
            $payload = json_decode($request['payload'], true, 512, JSON_THROW_ON_ERROR);
            $snapshot = $this->withCurrentCabinLabels(
                json_decode($request['snapshot'], true, 512, JSON_THROW_ON_ERROR)
            );
            $occurrences = $payload['proposed_occurrences'] ?? null;
            if (!is_array($occurrences) || $occurrences === []) {
                $firstStart = Recurrence::parseLocalDateTime(
                    (string) ($payload['first_start'] ?? $payload['starts_at'] ?? '')
                );
                $firstEnd = Recurrence::parseLocalDateTime((string) ($payload['ends_at'] ?? ''));
                $rule = ($payload['frequency'] ?? 'none') === 'none' ? null : $payload;
                $occurrences = Recurrence::generate($firstStart, $firstEnd, $rule);
                $occurrences = array_map(static fn(array $item): array => [
                    'starts_at' => $item['start']->format('Y-m-d\TH:i'),
                    'ends_at' => $item['end']->format('Y-m-d\TH:i'),
                ], $occurrences);
            }

            $proposalResourceIds = array_values(array_unique(array_map(
                'intval',
                $payload['resource_ids'] ?? []
            )));
            $original = null;
            foreach ($snapshot['occurrences'] ?? [] as $item) {
                if ((int) $item['id'] === (int) ($snapshot['target_id'] ?? $request['occurrence_id'])) {
                    $original = $item;
                    break;
                }
            }
            $allCabinIds = [];
            foreach ($snapshot['occurrences'] ?? [] as $item) {
                foreach ($item['cabins'] ?? [] as $cabin) {
                    $allCabinIds[] = (int) $cabin['cabin_id'];
                }
            }
            $allCabinIds = array_values(array_unique($allCabinIds));
            $lookupIds = array_values(array_unique(array_merge($proposalResourceIds, $allCabinIds)));
            if ($lookupIds === []) {
                continue;
            }
            $placeholders = implode(',', array_fill(0, count($lookupIds), '?'));
            $resourceLookup = $this->pdo->prepare(
                'SELECT r.id, r.name, rc.code AS type
                 FROM resources r JOIN resource_categories rc ON rc.id = r.category_id
                 WHERE r.id IN (' . $placeholders . ')'
            );
            $resourceLookup->execute($lookupIds);
            $resources = [];
            foreach ($resourceLookup->fetchAll() as $resource) {
                $resources[(int) $resource['id']] = $resource;
            }
            $bookedResources = array_values(array_filter(
                array_map(static fn(int $id): ?array => $resources[$id] ?? null, $proposalResourceIds)
            ));
            if ($resourceType !== 'cabin' && array_filter(
                $bookedResources,
                static fn(array $resource): bool => $resource['type'] === $resourceType
            ) === []) {
                continue;
            }
            $type = $typesByCode[$payload['event_type']] ?? null;
            $proposalDetails = [
                'title' => $request['title'],
                'team_name' => array_key_exists('team_name', $payload)
                    ? $payload['team_name'] : $request['team_name'],
                'opponent' => array_key_exists('opponent', $payload)
                    ? $payload['opponent'] : $request['opponent'],
            ];
            $recurrenceRule = ($payload['frequency'] ?? 'none') === 'none' ? null : $payload;
            $targetOccurrenceId = (int) $request['occurrence_id'];
            $firstAssignmentId = 0;
            foreach ($original['resources'] ?? [] as $assignment) {
                if ($assignment['status'] === 'confirmed') {
                    $firstAssignmentId = (int) $assignment['id'];
                    break;
                }
            }
            $resourceNames = implode(', ', array_column($bookedResources, 'name'));

            foreach ($occurrences as $index => $occurrence) {
                $proposalStart = Recurrence::parseLocalDateTime((string) $occurrence['starts_at']);
                $proposalEnd = Recurrence::parseLocalDateTime((string) $occurrence['ends_at']);
                if (Recurrence::toDatabase($proposalStart) >= $rangeEnd
                    || Recurrence::toDatabase($proposalEnd) <= $rangeStart) {
                    continue;
                }
                $cabinSource = $original;
                if (isset($snapshot['occurrences'][$index])) {
                    $cabinSource = $snapshot['occurrences'][$index];
                }
                $cabinsById = [];
                foreach ($cabinSource['cabins'] ?? [] as $cabin) {
                    $cabinsById[(int) $cabin['cabin_id']] = $cabin;
                }
                $matchingResources = $resourceType === 'cabin'
                    ? array_values(array_filter(
                        array_map(
                            static fn(int $id): ?array => $resources[$id] ?? null,
                            array_keys($cabinsById)
                        ),
                        static fn(array $resource): bool => $resource['type'] === 'cabin'
                    ))
                    : array_values(array_filter(
                        $bookedResources,
                        static fn(array $resource): bool => $resource['type'] === $resourceType
                    ));
                $assignedCabinNames = array_values(array_filter(array_map(
                    static fn(int $id): ?string => isset($resources[$id]) ? $resources[$id]['name'] : null,
                    array_keys($cabinsById)
                )));
                $assignedCabins = [];
                foreach ($cabinsById as $id => $assignedCabin) {
                    if (isset($resources[$id])) {
                        $assignedCabins[] = [
                            'name' => $resources[$id]['name'],
                            'label' => $assignedCabin['label'] ?? null,
                        ];
                    }
                }
                usort($assignedCabins, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
                foreach ($matchingResources as $resource) {
                    $isCabin = $resourceType === 'cabin';
                    $cabin = $isCabin ? ($cabinsById[(int) $resource['id']] ?? null) : null;
                    $events[] = [
                        'assignment_id' => $firstAssignmentId,
                        'occurrence_id' => $targetOccurrenceId,
                        'group_id' => (int) $snapshot['group_id'],
                        'resource_id' => (int) $resource['id'],
                        'resource_name' => $resource['name'],
                        'resource_type' => $resource['type'],
                        'event_type' => $payload['event_type'],
                        'event_type_name' => $type['name'] ?? ($payload['event_type'] === 'bus' ? 'Fahrzeug' : $payload['event_type']),
                        'event_type_color' => $type['color_hex'] ?? BookingTypeService::palette()['violet-light']['hex'],
                        'event_type_text_color' => $type['text_hex'] ?? BookingTypeService::palette()['violet-light']['text_hex'],
                        'title' => $proposalDetails['title'],
                        'team_name' => $proposalDetails['team_name'],
                        'opponent' => $proposalDetails['opponent'],
                        'display_title' => self::publicTitle($proposalDetails),
                        'game_start_time' => $payload['game_start_time'] ?? null,
                        'private_notes' => null,
                        'start' => $proposalStart->format(DATE_ATOM),
                        'end' => $proposalEnd->format(DATE_ATOM),
                        'status' => 'pending',
                        'occurrence_status' => 'confirmed',
                        'resource_names' => $resourceNames,
                        'cabin_ids' => $isCabin ? [(int) $resource['id']] : array_map('intval', array_keys($cabinsById)),
                        'is_attached_cabin' => $isCabin,
                        'cabin_id' => $isCabin ? (int) $resource['id'] : null,
                        'cabins' => $isCabin ? $resource['name'] : implode(', ', $assignedCabinNames),
                        'cabins_detail' => $assignedCabins,
                        'cabin_label' => $cabin['label'] ?? null,
                        'recurrence_rule' => $recurrenceRule,
                        'is_change_proposal' => true,
                        'change_request_id' => (int) $request['id'],
                    ];
                }
            }
        }

        return $events;
    }

    public function requests(
        array $actor, bool $includeClosed = false, int $page = 1, int $pageSize = 10, ?int $focusOccurrenceId = null
    ): array
    {
        $isStaff = in_array($actor['role'], ['admin', 'manager'], true);
        $groupSeries = 'g.recurrence_rule IS NOT NULL';
        $requestEntryKey = "CASE WHEN {$groupSeries}"
            . " THEN CONCAT('series:', g.id) ELSE CONCAT('occurrence:', o.id) END";
        if ($isStaff) {
            $where = 'g.requested_by IS NOT NULL';
            $params = [];
        } else {
            $where = 'g.requested_by = :user_id';
            $params = ['user_id' => $actor['id']];
        }
        $requestCutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-3 months')
            ->format('Y-m-d H:i:s');
        $where .= ' AND (o.starts_at >= :request_cutoff OR (g.recurrence_rule IS NOT NULL'
            . ' AND EXISTS (SELECT 1 FROM booking_occurrences visible'
            . ' WHERE visible.group_id = g.id AND visible.starts_at >= :series_cutoff))'
            . ($focusOccurrenceId === null ? '' : ' OR o.id = :focus_occurrence OR (g.recurrence_rule IS NOT NULL'
                . ' AND g.id = (SELECT focal.group_id FROM booking_occurrences focal WHERE focal.id = :focus_series))')
            . ')';
        $params['request_cutoff'] = $requestCutoff;
        $params['series_cutoff'] = $requestCutoff;
        if ($focusOccurrenceId !== null) {
            $params['focus_occurrence'] = $focusOccurrenceId;
            $params['focus_series'] = $focusOccurrenceId;
        }
        if (!$includeClosed) {
            $where .= " AND (a.status = 'pending' OR EXISTS (
                SELECT 1
                FROM booking_change_requests cr
                JOIN booking_occurrences changed ON changed.id = cr.occurrence_id
                WHERE changed.group_id = g.id AND cr.kind = 'change' AND cr.status = 'pending'
            ))";
        }

        $pageSize = max(1, min(50, $pageSize));
        $count = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT {$requestEntryKey})
             FROM booking_resource_assignments a
             JOIN booking_occurrences o ON o.id = a.occurrence_id
             JOIN booking_groups g ON g.id = o.group_id
             WHERE {$where}"
        );
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pageCount = max(1, (int) ceil($total / $pageSize));
        $page = min(max(1, $page), $pageCount);
        $offset = ($page - 1) * $pageSize;

        $statement = $this->pdo->prepare(
            "SELECT COALESCE(MIN(CASE WHEN a.status = 'pending' THEN a.id END), MIN(a.id)) AS assignment_id,
                    GROUP_CONCAT(DISTINCT CASE WHEN a.status = 'pending' THEN a.id END ORDER BY a.id SEPARATOR ',')
                        AS pending_assignment_ids,
                    COALESCE(MIN(CASE WHEN a.status = 'pending' THEN o.id END), MIN(o.id)) AS occurrence_id, g.id AS group_id,
                    CASE WHEN SUM(a.status = 'pending') > 0 THEN 'pending' ELSE MIN(o.status) END AS assignment_status,
                    MIN(o.status) AS occurrence_status,
                    MIN(o.event_type) AS event_type, MIN(o.title) AS title, MIN(o.team_name) AS team_name,
                    MIN(o.opponent) AS opponent,
                    MIN(o.private_notes) AS private_notes,
                    MIN(o.starts_at) AS starts_at, MAX(o.ends_at) AS ends_at,
                    MIN(o.rejection_reason) AS rejection_reason,
                    MAX(CASE WHEN {$groupSeries} THEN 1 ELSE 0 END) AS is_series_summary,
                    COUNT(DISTINCT o.id) AS occurrence_count,
                    GROUP_CONCAT(DISTINCT o.id ORDER BY o.id SEPARATOR ',') AS occurrence_ids,
                    GROUP_CONCAT(DISTINCT r.id ORDER BY r.id SEPARATOR ',') AS resource_ids,
                    GROUP_CONCAT(DISTINCT r.name ORDER BY r.name SEPARATOR ', ') AS resource_names,
                    MIN(rc.code) AS resource_type,
                    u.name AS requester_name,
                    u.email AS requester_email,
                    GROUP_CONCAT(DISTINCT c.name ORDER BY c.name SEPARATOR ', ') AS cabins
             FROM booking_resource_assignments a
             JOIN booking_occurrences o ON o.id = a.occurrence_id
             JOIN booking_groups g ON g.id = o.group_id
             JOIN resources r ON r.id = a.resource_id
             JOIN resource_categories rc ON rc.id = r.category_id
             LEFT JOIN users u ON u.id = g.requested_by
             LEFT JOIN booking_cabin_assignments bca ON bca.occurrence_id = o.id
             LEFT JOIN resources c ON c.id = bca.cabin_id
             WHERE {$where}
             GROUP BY {$requestEntryKey}, g.id, u.id, u.name, u.email
             ORDER BY MAX(g.created_at) DESC, g.id DESC
             LIMIT {$pageSize} OFFSET {$offset}"
        );
        $statement->execute($params);
        $items = $statement->fetchAll();
        $start = $this->pdo->prepare('SELECT starts_at FROM booking_occurrences WHERE id = :id');
        foreach ($items as &$item) {
            $start->execute(['id' => $item['occurrence_id']]);
            $item['target_starts_at'] = $start->fetchColumn();
        }
        unset($item);

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'page_count' => $pageCount,
            'page_size' => $pageSize,
        ];
    }

    public function bookingLinkDetails(int $occurrenceId, array $actor): ?array
    {
        $staff = in_array($actor['role'] ?? '', ['admin', 'manager'], true);
        if (!$staff && ($actor['role'] ?? '') !== 'trainer') {
            throw new RuntimeException('Für den Zugriff auf die Buchung fehlen die Rechte.');
        }
        $statement = $this->pdo->prepare(
            "SELECT o.id, o.group_id, o.starts_at, o.status,
                    CASE WHEN SUM(a.status = 'pending') > 0 THEN 'pending' ELSE o.status END AS assignment_status,
                    COALESCE(MIN(rc.code), 'pitch') AS resource_type,
                    MAX(g.requested_by) AS requested_by
             FROM booking_occurrences o
             JOIN booking_groups g ON g.id = o.group_id
             LEFT JOIN booking_resource_assignments a ON a.occurrence_id = o.id
             LEFT JOIN resources r ON r.id = a.resource_id
             LEFT JOIN resource_categories rc ON rc.id = r.category_id
             WHERE o.id = :occurrence_id"
                . ($staff ? '' : ' AND (g.requested_by IS NULL OR g.requested_by = :requester_id)') . "
             GROUP BY o.id, o.group_id, o.starts_at, o.status"
        );
        $params = ['occurrence_id' => $occurrenceId];
        if (!$staff) {
            $params['requester_id'] = (int) $actor['id'];
        }
        $statement->execute($params);
        $details = $statement->fetch();
        if ($details === false) {
            return null;
        }

        return [
            'occurrence_id' => (int) $details['id'],
            'group_id' => (int) $details['group_id'],
            'start' => Recurrence::fromDatabase($details['starts_at'])
                ->setTimezone(new DateTimeZone('Europe/Berlin'))
                ->format(DATE_ATOM),
            'resource_type' => $details['resource_type'],
            'status' => $details['assignment_status'],
            'is_request' => $details['requested_by'] !== null,
        ];
    }

    public function requestLinkDetails(int $occurrenceId, array $actor): ?array
    {
        $details = $this->bookingLinkDetails($occurrenceId, $actor);
        return $details !== null && $details['is_request'] ? $details : null;
    }

    public function requestPageForOccurrence(
        int $occurrenceId,
        array $actor,
        bool $includeClosed = false,
        int $pageSize = 10
    ): ?int {
        $isStaff = in_array($actor['role'], ['admin', 'manager'], true);
        $where = $isStaff ? 'g.requested_by IS NOT NULL' : 'g.requested_by = :user_id';
        $params = $isStaff ? [] : ['user_id' => $actor['id']];
        $requestCutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-3 months')
            ->format('Y-m-d H:i:s');
        $where .= ' AND (o.starts_at >= :request_cutoff OR (g.recurrence_rule IS NOT NULL'
            . ' AND EXISTS (SELECT 1 FROM booking_occurrences visible'
            . ' WHERE visible.group_id = g.id AND visible.starts_at >= :series_cutoff))'
            . ' OR o.id = :focus_occurrence OR (g.recurrence_rule IS NOT NULL'
            . ' AND g.id = (SELECT focal.group_id FROM booking_occurrences focal WHERE focal.id = :focus_series)))';
        $params['request_cutoff'] = $requestCutoff;
        $params['series_cutoff'] = $requestCutoff;
        $params['focus_occurrence'] = $occurrenceId;
        $params['focus_series'] = $occurrenceId;
        if (!$includeClosed) {
            $where .= " AND (a.status = 'pending' OR EXISTS (
                SELECT 1 FROM booking_change_requests cr
                JOIN booking_occurrences changed ON changed.id = cr.occurrence_id
                WHERE changed.group_id = g.id AND cr.kind = 'change' AND cr.status = 'pending'
            ))";
        }

        $target = $this->pdo->prepare(
            "SELECT g.id, g.created_at
             FROM booking_resource_assignments a
             JOIN booking_occurrences o ON o.id = a.occurrence_id
             JOIN booking_groups g ON g.id = o.group_id
             WHERE o.id = :occurrence_id AND {$where}
             LIMIT 1"
        );
        $target->execute($params + ['occurrence_id' => $occurrenceId]);
        $targetGroup = $target->fetch();
        if ($targetGroup === false) {
            return null;
        }

        $pageSize = max(1, min(50, $pageSize));
        $ahead = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT CASE WHEN g.recurrence_rule IS NOT NULL
                       THEN CONCAT('series:', g.id) ELSE CONCAT('occurrence:', o.id) END)
             FROM booking_resource_assignments a
             JOIN booking_occurrences o ON o.id = a.occurrence_id
             JOIN booking_groups g ON g.id = o.group_id
             WHERE {$where}
               AND (g.created_at > :target_created_at
                    OR (g.created_at = :target_created_at_equal AND g.id > :target_group_id))"
        );
        $ahead->execute($params + [
            'target_created_at' => $targetGroup['created_at'],
            'target_created_at_equal' => $targetGroup['created_at'],
            'target_group_id' => $targetGroup['id'],
        ]);
        return intdiv((int) $ahead->fetchColumn(), $pageSize) + 1;
    }

    public function pendingSeriesAssignmentIds(int $occurrenceId, array $actor): array
    {
        $details = $this->editablePendingRequest($occurrenceId, $actor);
        $statement = $this->pdo->prepare(
            "SELECT a.id FROM booking_resource_assignments a
             JOIN booking_occurrences o ON o.id = a.occurrence_id
             WHERE o.group_id = (SELECT group_id FROM booking_occurrences WHERE id = :id)
               AND a.status = 'pending' ORDER BY a.id"
        );
        $statement->execute(['id' => $details['occurrence_id']]);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public function approve(array $assignmentIds, array $actor, array $cabinIds = []): array
    {
        if (!in_array($actor['role'], ['admin', 'manager'], true)) {
            throw new RuntimeException('Für Freigaben fehlen die Rechte.');
        }

        $assignmentIds = $this->normalizeIds($assignmentIds);
        if ($assignmentIds === []) {
            throw new RuntimeException('Wähle mindestens eine Anfrage aus.');
        }
        $cabinIds = $this->validateCabins($cabinIds, true);

        $result = ['approved' => 0, 'mail_errors' => []];
        $affectedGroups = [];
        $queuedByGroup = [];

        $this->pdo->beginTransaction();
        try {
            $assignments = $this->loadAssignmentsForUpdate($assignmentIds);
            if (count($assignments) !== count($assignmentIds)) {
                throw new RuntimeException('Eine oder mehrere Anfragen wurden nicht gefunden.');
            }

            $lockIds = $cabinIds;
            foreach ($assignments as $assignment) {
                if ($cabinIds !== [] && ($assignment['resource_type'] !== 'pitch' || $assignment['status'] !== 'pending')) {
                    throw new RuntimeException('Kabinen können nur offenen Platzanfragen zugeordnet werden.');
                }
                $lockIds[] = (int) $assignment['resource_id'];
                $lockIds = array_merge($lockIds, $assignment['cabin_ids']);
            }
            $this->lockResources($lockIds);
            $this->validateCabins($cabinIds, true);
            $insertCabin = $this->pdo->prepare(
                'INSERT INTO booking_cabin_assignments (occurrence_id, cabin_id) VALUES (:occurrence_id, :cabin_id)
                 ON DUPLICATE KEY UPDATE cabin_id = VALUES(cabin_id)'
            );
            foreach ($assignments as $assignment) {
                if ($assignment['status'] !== 'pending') {
                    continue;
                }

                if ($assignment['event_type'] === 'bus') {
                    $this->requiredTitle($assignment['title'], false, true);
                }
                foreach ($cabinIds as $cabinId) {
                    $insertCabin->execute(['occurrence_id' => $assignment['occurrence_id'], 'cabin_id' => $cabinId]);
                }
                $this->setAssignmentStatus((int) $assignment['id'], 'confirmed');
                $result['approved']++;
                $groupId = (int) $assignment['group_id'];
                $this->refreshOccurrenceStatus((int) $assignment['occurrence_id']);
                if (!array_key_exists($groupId, $affectedGroups)) {
                    $queuedByGroup[$groupId] = $this->pendingRequestNotifications($groupId);
                    $affectedGroups[$groupId] = [];
                }
                $affectedGroups[$groupId][(int) $assignment['occurrence_id']] =
                    $this->requestNotificationDetails((int) $assignment['occurrence_id']);
            }

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        foreach ($affectedGroups as $groupId => $occurrences) {
            $details = $this->futureNotificationDetails($occurrences);
            $result['mail_errors'] = array_merge(
                $result['mail_errors'],
                $this->refreshPendingRequestNotifications([$groupId], $queuedByGroup[$groupId])
            );
            if ($details !== null) {
                $result['mail_errors'] = array_merge(
                    $result['mail_errors'],
                    $this->notifyRequesterOfRequest($details, 'freigegeben')
                );
                $body = $this->bookingNoticeBody($details, 'Die Buchung deiner Mannschaft wurde freigegeben.');
                $result['mail_errors'] = array_merge(
                    $result['mail_errors'],
                    $this->notifyTeamTrainers(
                        $details,
                        'Buchung freigegeben',
                        $body,
                        (string) $details['starts_at'],
                        (int) $details['id'],
                        (int) ($details['requester_id'] ?? 0)
                    )
                );
            }
        }

        return $result;
    }

    public function reject(array $assignmentIds, array $actor, string $reason): array
    {
        if (!in_array($actor['role'], ['admin', 'manager'], true)) {
            throw new RuntimeException('Für Ablehnungen fehlen die Rechte.');
        }
        $assignmentIds = $this->normalizeIds($assignmentIds);
        if ($assignmentIds === []) {
            throw new RuntimeException('Wähle mindestens eine Anfrage aus.');
        }
        $reason = trim($reason);
        if ($reason === '' || preg_match('/[^\s\p{Z}]/u', $reason) !== 1) {
            throw new RuntimeException('Bitte gib eine Begründung für die Ablehnung an.');
        }
        if (mb_strlen($reason) > 500) {
            throw new RuntimeException('Die Begründung darf höchstens 500 Zeichen lang sein.');
        }

        $groups = [];
        $queuedByGroup = [];
        $this->pdo->beginTransaction();
        try {
            foreach ($assignmentIds as $id) {
                $details = $this->assignmentDetails($id);
                if ($details === null || $details['status'] !== 'pending') {
                    throw new RuntimeException('Eine oder mehrere Anfragen sind nicht mehr offen.');
                }
                $this->setAssignmentStatus($id, 'rejected');
                $this->pdo->prepare(
                    'UPDATE booking_occurrences SET rejection_reason = :reason WHERE id = :id'
                )->execute(['reason' => $reason, 'id' => $details['occurrence_id']]);
                $this->refreshOccurrenceStatus((int) $details['occurrence_id']);
                $groupId = (int) $details['group_id'];
                if (!array_key_exists($groupId, $groups)) {
                    $queuedByGroup[$groupId] = $this->pendingRequestNotifications($groupId);
                    $groups[$groupId] = [];
                }
                $groups[$groupId][(int) $details['occurrence_id']] =
                    $this->requestNotificationDetails((int) $details['occurrence_id']);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $mailErrors = [];
        foreach ($groups as $groupId => $occurrences) {
            $details = $this->futureNotificationDetails($occurrences);
            $mailErrors = array_merge(
                $mailErrors,
                $this->refreshPendingRequestNotifications([$groupId], $queuedByGroup[$groupId])
            );
            if ($details !== null) {
                $mailErrors = array_merge(
                    $mailErrors,
                    $this->notifyRequesterOfRequest($details, 'abgelehnt', $reason)
                );
            }
        }

        return $mailErrors;
    }

    public function deletePendingRequests(array $assignmentIds, array $actor): array
    {
        if ($actor['role'] !== 'trainer') {
            throw new RuntimeException('Für das Löschen fehlen die Rechte.');
        }
        $assignmentIds = $this->normalizeIds($assignmentIds);
        if ($assignmentIds === []) {
            throw new RuntimeException('Wähle mindestens eine Anfrage aus.');
        }

        $this->pdo->beginTransaction();
        try {
            $assignments = [];
            foreach ($assignmentIds as $id) {
                $details = $this->assignmentDetails($id, true);
                if ($details === null
                    || (int) $details['requested_by'] !== (int) $actor['id']
                    || $details['status'] !== 'pending') {
                    throw new RuntimeException('Du kannst nur eigene offene Anfragen löschen.');
                }
                $assignments[] = $details;
            }

            $notificationDetails = [];
            foreach ($assignments as $assignment) {
                $occurrenceId = (int) $assignment['occurrence_id'];
                if (!array_key_exists($occurrenceId, $notificationDetails)) {
                    $notificationDetails[$occurrenceId] = $this->requestNotificationDetails($occurrenceId);
                }
            }

            $this->deleteOverrideReferences($assignmentIds);
            $placeholders = implode(',', array_fill(0, count($assignmentIds), '?'));
            $this->pdo->prepare(
                "DELETE FROM booking_resource_assignments WHERE id IN ({$placeholders})"
            )->execute($assignmentIds);

            $occurrences = [];
            $groups = [];
            foreach ($assignments as $assignment) {
                $occurrenceId = (int) $assignment['occurrence_id'];
                $groupId = (int) $assignment['group_id'];
                $occurrences[$occurrenceId] = true;
                $groups[$groupId] = true;
            }
            $queuedByGroup = [];
            foreach (array_keys($groups) as $groupId) {
                $queuedByGroup[$groupId] = $this->pendingRequestNotifications($groupId);
            }

            $remainingAssignments = $this->pdo->prepare(
                "SELECT COUNT(*) FROM booking_resource_assignments
                 WHERE occurrence_id = :id AND status IN ('pending', 'confirmed')"
            );
            foreach (array_keys($occurrences) as $occurrenceId) {
                $remainingAssignments->execute(['id' => $occurrenceId]);
                if ((int) $remainingAssignments->fetchColumn() === 0) {
                    $remainingIds = $this->pdo->prepare(
                        'SELECT id FROM booking_resource_assignments WHERE occurrence_id = :id'
                    );
                    $remainingIds->execute(['id' => $occurrenceId]);
                    $this->deleteOverrideReferences(array_map('intval', $remainingIds->fetchAll(PDO::FETCH_COLUMN)));
                    $this->pdo->prepare('DELETE FROM booking_occurrences WHERE id = :id')
                        ->execute(['id' => $occurrenceId]);
                } else {
                    $this->refreshOccurrenceStatus($occurrenceId);
                }
            }

            $remainingOccurrences = $this->pdo->prepare(
                'SELECT COUNT(*) FROM booking_occurrences WHERE group_id = :id'
            );
            foreach (array_keys($groups) as $groupId) {
                $remainingOccurrences->execute(['id' => $groupId]);
                if ((int) $remainingOccurrences->fetchColumn() === 0) {
                    $this->pdo->prepare('DELETE FROM booking_groups WHERE id = :id')
                        ->execute(['id' => $groupId]);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $mailErrors = [];
        foreach ($queuedByGroup as $groupId => $queued) {
            $mailErrors = array_merge(
                $mailErrors,
                $this->refreshPendingRequestNotifications([$groupId], $queued)
            );
        }
        $details = $this->futureNotificationDetails($notificationDetails);
        if ($details === null) {
            return $mailErrors;
        }

        $firstOccurrenceId = (int) $details['id'];

        return array_merge(
            $mailErrors,
            $this->notifyApprovers(
                'deleted',
                $this->occurrenceDetails($firstOccurrenceId) === null ? null : $firstOccurrenceId,
                $details
            ),
            $this->notifyRequesterOfRequest($details, 'gelöscht')
        );
    }

    public function deleteInPeriod(string $from, string $until, string $selection, array $actor, bool $allDates = false): array
    {
        $role = $actor['role'] ?? '';
        if (!in_array($role, ['admin', 'manager'], true)) {
            throw new RuntimeException('Für das Löschen fehlen die Rechte.');
        }
        if (!in_array($selection, ['all', 'manual', 'spielplus'], true)) {
            throw new RuntimeException('Die Auswahl der zu löschenden Termine ist ungültig.');
        }
        $parameters = [];
        $range = '1 = 1';
        if (!$allDates) {
            foreach ([$from, $until] as $date) {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                    || Recurrence::parseLocalDateTime($date . 'T00:00')->format('Y-m-d') !== $date) {
                    throw new RuntimeException('Bitte gib einen gültigen Löschzeitraum an.');
                }
            }
            $start = Recurrence::parseLocalDateTime($from . 'T00:00');
            $end = Recurrence::parseLocalDateTime($until . 'T00:00');
            if ($end < $start) {
                throw new RuntimeException('Das Bis-Datum darf nicht vor dem Von-Datum liegen.');
            }
            $parameters = [
                'start' => Recurrence::toDatabase($start),
                'end' => Recurrence::toDatabase($end->modify('+1 day')),
            ];
            $range = 'o.starts_at >= :start AND o.starts_at < :end';
        }
        $source = match ($selection) {
            'spielplus' => ' AND o.is_spielplus_import = 1',
            'manual' => ' AND o.is_spielplus_import = 0',
            default => '',
        };
        $this->pdo->beginTransaction();
        try {
            $groups = $this->pdo->prepare(
                "SELECT g.id FROM booking_groups g
                 WHERE EXISTS (SELECT 1 FROM booking_occurrences o WHERE o.group_id = g.id AND {$range}{$source})
                 ORDER BY g.id FOR UPDATE"
            );
            $groups->execute(array_intersect_key($parameters, array_flip(['start', 'end'])));
            $groupIds = array_map('intval', $groups->fetchAll(PDO::FETCH_COLUMN));
            $queuedByGroup = [];
            foreach ($groupIds as $groupId) {
                $queuedByGroup[$groupId] = $this->pendingRequestNotifications($groupId);
            }
            $assignments = $this->pdo->prepare(
                "SELECT a.id, a.occurrence_id FROM booking_resource_assignments a
                 JOIN booking_occurrences o ON o.id = a.occurrence_id
                 WHERE {$range}{$source} ORDER BY o.id, a.id FOR UPDATE"
            );
            $assignments->execute($parameters);
            $rows = $assignments->fetchAll();
            $assignmentIds = array_map('intval', array_column($rows, 'id'));
            $occurrences = $this->pdo->prepare(
                "SELECT o.id FROM booking_occurrences o WHERE {$range}{$source} ORDER BY o.id FOR UPDATE"
            );
            $occurrences->execute($parameters);
            $occurrenceIds = array_map('intval', $occurrences->fetchAll(PDO::FETCH_COLUMN));
            $deletedOccurrences = 0;
            foreach (array_chunk($assignmentIds, 500) as $ids) {
                $this->deleteOverrideReferences($ids);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $this->pdo->prepare("DELETE FROM booking_resource_assignments WHERE id IN ({$placeholders})")
                    ->execute($ids);
            }
            $remaining = $this->pdo->prepare(
                'SELECT COUNT(*) FROM booking_resource_assignments WHERE occurrence_id = :id'
            );
            $deleteOccurrence = $this->pdo->prepare('DELETE FROM booking_occurrences WHERE id = :id');
            foreach ($occurrenceIds as $id) {
                $remaining->execute(['id' => $id]);
                if ((int) $remaining->fetchColumn() === 0) {
                    $this->notifications->cancelPendingActionNotifications($id, 'change');
                    $deleteOccurrence->execute(['id' => $id]);
                    $deletedOccurrences++;
                } else {
                    $this->refreshOccurrenceStatus($id);
                }
            }
            $deleteGroup = $this->pdo->prepare(
                'DELETE FROM booking_groups WHERE id = :id
                 AND NOT EXISTS (SELECT 1 FROM booking_occurrences WHERE group_id = :group_id)'
            );
            foreach ($groupIds as $id) {
                $deleteGroup->execute(['id' => $id, 'group_id' => $id]);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        $mailErrors = [];
        foreach ($queuedByGroup as $groupId => $queued) {
            $mailErrors = array_merge(
                $mailErrors,
                $this->refreshPendingRequestNotifications([$groupId], $queued)
            );
        }
        return [
            'affected' => count($occurrenceIds), 'deleted' => $deletedOccurrences,
            'assignments' => count($rows), 'mail_errors' => $mailErrors,
        ];
    }

    public function cancel(
        int $assignmentId,
        array $actor,
        string $scope = 'one',
        bool $notifySpielplus = false
    ): array
    {
        if (!in_array($actor['role'], ['admin', 'manager'], true)) {
            throw new RuntimeException('Für das Löschen fehlen die Rechte.');
        }
        if (!in_array($scope, ['one', 'future'], true)) {
            throw new RuntimeException('Löschumfang ungültig.');
        }

        $details = $this->assignmentDetails($assignmentId);
        if ($details === null || $details['status'] !== 'confirmed') {
            throw new RuntimeException('Die bestätigte Buchung wurde nicht gefunden.');
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM booking_groups WHERE id = :id FOR UPDATE')
                ->execute(['id' => $details['group_id']]);
            $details = $this->assignmentDetails($assignmentId, true);
            if ($details === null || $details['status'] !== 'confirmed') {
                throw new RuntimeException('Die bestätigte Buchung wurde inzwischen geändert.');
            }
            if ($scope === 'future') {
                $occurrenceQuery = $this->pdo->prepare(
                    'SELECT id FROM booking_occurrences
                     WHERE group_id = :group_id AND occurrence_no >= :occurrence_no
                     ORDER BY occurrence_no FOR UPDATE'
                );
                $occurrenceQuery->execute([
                    'group_id' => $details['group_id'],
                    'occurrence_no' => $details['occurrence_no'],
                ]);
                $occurrenceIds = array_map('intval', $occurrenceQuery->fetchAll(PDO::FETCH_COLUMN));
            } else {
                $occurrenceIds = [(int) $details['occurrence_id']];
            }
            $mailOccurrences = [];
            foreach ($occurrenceIds as $id) {
                $mailOccurrences[] = $this->requestNotificationDetails($id);
            }
            $mailDetails = $this->futureNotificationDetails($mailOccurrences);
            foreach ($occurrenceIds as $occurrenceId) {
                $this->notifications->cancelPendingActionNotifications($occurrenceId);
            }
            $placeholders = implode(',', array_fill(0, count($occurrenceIds), '?'));
            $assignmentQuery = $this->pdo->prepare(
                "SELECT id FROM booking_resource_assignments WHERE occurrence_id IN ({$placeholders}) FOR UPDATE"
            );
            $assignmentQuery->execute($occurrenceIds);
            $this->deleteOverrideReferences(array_map('intval', $assignmentQuery->fetchAll(PDO::FETCH_COLUMN)));
            $this->pdo->prepare(
                "DELETE FROM booking_change_requests
                 WHERE occurrence_id IN ({$placeholders}) AND status = 'pending'"
            )->execute($occurrenceIds);
            $this->pdo->prepare(
                "DELETE FROM booking_occurrences WHERE id IN ({$placeholders})"
            )->execute($occurrenceIds);

            $remainingOccurrences = $this->pdo->prepare(
                'SELECT COUNT(*) FROM booking_occurrences WHERE group_id = :group_id'
            );
            $remainingOccurrences->execute(['group_id' => $details['group_id']]);
            if ((int) $remainingOccurrences->fetchColumn() === 0) {
                $this->pdo->prepare('DELETE FROM booking_groups WHERE id = :id')
                    ->execute(['id' => $details['group_id']]);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $mailErrors = [];
        foreach ($mailOccurrences as $occurrence) {
            if ($occurrence === null || ($occurrence['event_type'] ?? '') !== 'match') {
                continue;
            }
            $occurrenceId = (int) $occurrence['id'];
            if (!$notifySpielplus || trim((string) ($occurrence['opponent'] ?? '')) === '') {
                $this->spielplusNotifications->discardPending($occurrenceId);
                continue;
            }
            try {
                if (!$this->spielplusNotifications->enqueueCancellation($occurrence, $occurrenceId)) {
                    $this->spielplusNotifications->discardPending($occurrenceId);
                    $mailErrors[] = 'SpielPlus-Mail konnte nicht vorgemerkt werden: Ansprechpartner fehlt.';
                }
            } catch (Throwable $exception) {
                $mailErrors[] = 'SpielPlus-Mail konnte nicht vorgemerkt werden: ' . $exception->getMessage();
            }
        }
        $mailErrors = array_merge($mailErrors, $mailDetails === null ? [] : $this->notifyRequesterOfRequest(
            $mailDetails,
            'Buchung gelöscht'
        ));
        if ($mailDetails !== null) {
            $mailErrors = array_merge($mailErrors, $this->notifyTeamTrainers(
                $mailDetails,
                'Buchung storniert',
                $this->bookingNoticeBody(
                    $mailDetails,
                    'Die Buchung wurde storniert.'
                ),
                (string) $mailDetails['starts_at'],
                null,
                (int) ($mailDetails['requester_id'] ?? 0)
            ));
        }

        return [
            'cancelled' => count($occurrenceIds),
            'mail_attempted' => trim((string) ($mailDetails['requester_email'] ?? '')) !== '',
            'mail_errors' => $mailErrors,
        ];
    }

    public function cancelOwnBooking(int $occurrenceId, array $actor): array
    {
        if (($actor['role'] ?? '') !== 'trainer') {
            throw new RuntimeException('Für die Stornierung fehlen die Rechte.');
        }
        $target = $this->occurrenceDetails($occurrenceId);
        if ($target === null || $target['status'] !== 'confirmed'
            || (int) $target['requested_by'] !== (int) $actor['id']) {
            throw new RuntimeException('Die bestätigte Buchung wurde nicht gefunden.');
        }
        if ($target['event_type'] === 'match') {
            return $this->requestConfirmedChange($occurrenceId, ['scope' => 'one'], $actor, true);
        }

        $this->pdo->beginTransaction();
        try {
            $groupId = (int) $target['group_id'];
            $this->pdo->prepare('SELECT id FROM booking_groups WHERE id = :id FOR UPDATE')
                ->execute(['id' => $groupId]);
            $target = $this->occurrenceDetails($occurrenceId, true);
            if ($target === null || $target['status'] !== 'confirmed'
                || (int) $target['group_id'] !== $groupId
                || (int) $target['requested_by'] !== (int) $actor['id']) {
                throw new RuntimeException('Die Buchung wurde inzwischen geändert. Bitte öffne sie erneut.');
            }

            $mailDetails = $this->requestNotificationDetails($occurrenceId);
            if ($mailDetails === null) {
                throw new RuntimeException('Die Buchung wurde inzwischen geändert. Bitte öffne sie erneut.');
            }
            $assignments = $this->pdo->prepare(
                'SELECT id FROM booking_resource_assignments WHERE occurrence_id = :id FOR UPDATE'
            );
            $assignments->execute(['id' => $occurrenceId]);
            $this->notifications->cancelPendingActionNotifications($occurrenceId);
            $this->deleteOverrideReferences(array_map('intval', $assignments->fetchAll(PDO::FETCH_COLUMN)));
            $this->pdo->prepare(
                "DELETE FROM booking_change_requests WHERE occurrence_id = :id AND status = 'pending'"
            )->execute(['id' => $occurrenceId]);
            $this->pdo->prepare('DELETE FROM booking_occurrences WHERE id = :id')->execute(['id' => $occurrenceId]);

            $remaining = $this->pdo->prepare('SELECT COUNT(*) FROM booking_occurrences WHERE group_id = :id');
            $remaining->execute(['id' => $groupId]);
            if ((int) $remaining->fetchColumn() === 0) {
                $this->pdo->prepare('DELETE FROM booking_groups WHERE id = :id')->execute(['id' => $groupId]);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $mailDetails['affected_count'] = 1;
        $mailErrors = $this->notifyApprovers('cancelled', null, $mailDetails);
        $mailErrors = array_merge($mailErrors, $this->notifyTeamTrainers(
            $mailDetails,
            'Buchung storniert',
            $this->bookingNoticeBody($mailDetails, 'Die Buchung wurde storniert.'),
            (string) $mailDetails['starts_at'],
            null,
            (int) $actor['id']
        ));
        return [
            'cancelled' => 1,
            'mail_errors' => $mailErrors,
        ];
    }

    public function cancelCabin(int $occurrenceId, int $cabinId, array $actor, string $scope = 'one'): array
    {
        if (!in_array($actor['role'], ['admin', 'manager'], true)) {
            throw new RuntimeException('Für das Löschen fehlen die Rechte.');
        }
        if (!in_array($scope, ['one', 'future'], true)) {
            throw new RuntimeException('Löschumfang ungültig.');
        }

        $this->pdo->beginTransaction();
        try {
            $details = $this->occurrenceDetails($occurrenceId, true);
            if ($details === null || $details['status'] !== 'confirmed' || $details['event_type'] === 'bus') {
                throw new RuntimeException('Die bestätigte Kabinenbelegung wurde nicht gefunden.');
            }
            $cabin = $this->pdo->prepare('SELECT name FROM resources WHERE id = :id');
            $cabin->execute(['id' => $cabinId]);
            $cabinName = (string) $cabin->fetchColumn();
            $this->pdo->prepare('SELECT id FROM booking_groups WHERE id = :id FOR UPDATE')
                ->execute(['id' => $details['group_id']]);
            $occurrences = $this->occurrencesForScope(
                (int) $details['group_id'], $occurrenceId, $scope, false, true
            );
            $this->lockOccurrenceResources($occurrences, [$cabinId]);
            $delete = $this->pdo->prepare(
                'DELETE FROM booking_cabin_assignments WHERE occurrence_id = :occurrence_id AND cabin_id = :cabin_id'
            );
            $deleted = 0;
            $mailOccurrences = [];
            foreach ($occurrences as $selectedOccurrenceId) {
                $delete->execute(['occurrence_id' => $selectedOccurrenceId, 'cabin_id' => $cabinId]);
                $deleted += $delete->rowCount();
                if ($delete->rowCount() > 0) {
                    $mailOccurrences[] = $this->requestNotificationDetails($selectedOccurrenceId);
                }
            }
            if ($deleted === 0) {
                throw new RuntimeException('Die Kabine ist dieser Buchung nicht zugeordnet.');
            }
            $mailDetails = $this->futureNotificationDetails($mailOccurrences);
            if ($mailDetails !== null) {
                $mailDetails['cabin_names'] = $cabinName;
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return ['cancelled' => $deleted, 'mail_attempted' => trim((string) ($mailDetails['requester_email'] ?? '')) !== '',
            'mail_errors' => $mailDetails === null ? [] : $this->notifyRequesterOfRequest(
            $mailDetails, 'Kabine entfernt'
        )];
    }

    public function editableOccurrence(int $occurrenceId, array $actor, string $scope = 'one'): array
    {
        $row = $this->occurrenceDetails($occurrenceId);
        if ($row === null || $row['status'] !== 'confirmed') {
            throw new RuntimeException('Der bestätigte Termin wurde nicht gefunden.');
        }
        if (!in_array($actor['role'], ['admin', 'manager'], true)
            && (($actor['role'] ?? '') !== 'trainer' || (int) $row['requested_by'] !== (int) $actor['id'])) {
            throw new RuntimeException('Für Änderungen fehlen die Rechte.');
        }
        if (!in_array($scope, ['one', 'future', 'all'], true)) {
            throw new RuntimeException('Änderungsumfang ungültig.');
        }
        $resources = $this->pdo->prepare(
            "SELECT r.id, r.name, rc.code AS type, r.is_active
             FROM booking_resource_assignments a
             JOIN resources r ON r.id = a.resource_id
             JOIN resource_categories rc ON rc.id = r.category_id
             WHERE a.occurrence_id = :id AND a.status = 'confirmed' ORDER BY r.sort_order, r.id"
        );
        $resources->execute(['id' => $occurrenceId]);
        $assigned = $resources->fetchAll();
        if ($assigned === []) {
            throw new RuntimeException('Die Buchung hat keine bestätigte Ressourcenzuordnung.');
        }
        if ($assigned[0]['type'] === 'cabin') {
            throw new RuntimeException('Kabinen können nur zusammen mit einem Platz gebucht werden.');
        }
        $cabins = $this->pdo->prepare(
            "SELECT r.id, r.name, rc.code AS type, r.is_active, r.is_booking_cabin, bca.label
             FROM booking_cabin_assignments bca
             JOIN resources r ON r.id = bca.cabin_id
             JOIN resource_categories rc ON rc.id = r.category_id
             WHERE bca.occurrence_id = :id ORDER BY r.name, r.id"
        );
        $cabins->execute(['id' => $occurrenceId]);
        $assignedCabins = $cabins->fetchAll();
        $zone = new DateTimeZone('Europe/Berlin');

        $result = [
            'occurrence_id' => $occurrenceId,
            'event_type' => $row['event_type'],
            'resource_mode' => $assigned[0]['type'],
            'resource_ids' => array_map('intval', array_column($assigned, 'id')),
            'cabin_ids' => array_map('intval', array_column($assignedCabins, 'id')),
            'cabins_detail' => array_map(static fn(array $cabin): array => [
                'id' => (int) $cabin['id'],
                'name' => $cabin['name'],
                'is_custom' => (bool) $cabin['is_booking_cabin'],
                'label' => $cabin['label'],
            ], $assignedCabins),
            'resources' => array_merge($assigned, $assignedCabins),
            'title' => $row['title'],
            'team_name' => $row['team_name'],
            'opponent' => $row['opponent'],
            'game_start_time' => $row['game_start_time'],
            'private_notes' => $row['private_notes'],
            'start' => Recurrence::fromDatabase($row['starts_at'])->setTimezone($zone)->format(DATE_ATOM),
            'end' => Recurrence::fromDatabase($row['ends_at'])->setTimezone($zone)->format(DATE_ATOM),
            'recurrence_rule' => $row['recurrence_rule'] === null
                ? null : json_decode($row['recurrence_rule'], true, 512, JSON_THROW_ON_ERROR),
            'change_snapshot' => $actor['role'] === 'trainer'
                ? $this->snapshotHash($this->changeSnapshot($row, $scope)) : null,
            'scope_counts' => [
                'one' => 1,
                'future' => count($this->occurrencesForScope((int) $row['group_id'], $occurrenceId, 'future', true)),
                'all' => count($this->occurrencesForScope((int) $row['group_id'], $occurrenceId, 'all', true)),
            ],
        ];
        if ($actor['role'] === 'trainer') {
            $pending = $this->pdo->prepare(
                "SELECT id, kind, scope, status, payload, snapshot FROM booking_change_requests
                 WHERE occurrence_id = :id AND status = 'pending'"
            );
            $pending->execute(['id' => $occurrenceId]);
            $request = $pending->fetch();
            $result['pending_version'] = $this->changeRequestVersion($request === false ? null : $request);
            $result['pending_change'] = $request === false ? null : [
                'kind' => $request['kind'],
                'scope' => $request['scope'],
                'payload' => json_decode($request['payload'], true, 512, JSON_THROW_ON_ERROR),
            ];
            if ($request !== false && $request['kind'] === 'change' && $request['scope'] === $scope) {
                $proposed = $result['pending_change']['payload']['resource_ids'] ?? [];
                if ($proposed !== []) {
                    $placeholders = implode(',', array_fill(0, count($proposed), '?'));
                    $query = $this->pdo->prepare(
                        "SELECT r.id, r.name, rc.code AS type, r.is_active FROM resources r
                         JOIN resource_categories rc ON rc.id = r.category_id WHERE r.id IN ({$placeholders})"
                    );
                    $query->execute($proposed);
                    foreach ($query->fetchAll() as $resource) {
                        if (!in_array((int) $resource['id'], array_map('intval', array_column($result['resources'], 'id')), true)) {
                            $result['resources'][] = $resource;
                        }
                    }
                }
            }
        }
        return $result;
    }

    public function editablePendingRequest(int $occurrenceId, array $actor, string $scope = 'one'): array
    {
        $row = $this->occurrenceDetails($occurrenceId);
        $isStaff = in_array($actor['role'], ['admin', 'manager'], true);
        if ($row === null || $row['status'] !== 'pending'
            || (!$isStaff && ($actor['role'] !== 'trainer' || (int) $row['requested_by'] !== (int) $actor['id']))) {
            throw new RuntimeException('Die offene Buchungsanfrage wurde nicht gefunden.');
        }

        $resources = $this->pdo->prepare(
            "SELECT r.id, r.name, rc.code AS type, r.is_active
             FROM booking_resource_assignments a
             JOIN resources r ON r.id = a.resource_id
             JOIN resource_categories rc ON rc.id = r.category_id
             WHERE " . ($scope === 'all'
                ? "a.occurrence_id IN (SELECT id FROM booking_occurrences WHERE group_id = :id)"
                : "a.occurrence_id = :id") . " AND a.status = 'pending'
             GROUP BY r.id, r.name, rc.code, r.is_active, r.sort_order ORDER BY r.sort_order, r.id"
        );
        $resources->execute(['id' => $scope === 'all' ? $row['group_id'] : $occurrenceId]);
        $assigned = $resources->fetchAll();
        if ($assigned === []) {
            throw new RuntimeException('Die Anfrage hat keine offenen Ressourcenzuordnungen.');
        }

        $zone = new DateTimeZone('Europe/Berlin');
        $pendingScopeCounts = [
            'one' => 1,
            'future' => count($this->occurrencesForScope(
                (int) $row['group_id'], $occurrenceId, 'future', false, false, true
            )),
            'all' => count($this->occurrencesForScope(
                (int) $row['group_id'], $occurrenceId, 'all', false, false, true
            )),
        ];

        return [
            'occurrence_id' => $occurrenceId,
            'event_type' => $row['event_type'],
            'resource_mode' => $assigned[0]['type'],
            'resource_ids' => array_map('intval', array_column($assigned, 'id')),
            'cabin_ids' => [],
            'resources' => $assigned,
            'title' => $row['title'],
            'team_name' => $row['team_name'],
            'opponent' => $row['opponent'],
            'game_start_time' => $row['game_start_time'],
            'private_notes' => $row['private_notes'],
            'start' => Recurrence::fromDatabase($row['starts_at'])->setTimezone($zone)->format(DATE_ATOM),
            'end' => Recurrence::fromDatabase($row['ends_at'])->setTimezone($zone)->format(DATE_ATOM),
            'recurrence_rule' => $row['recurrence_rule'] === null
                ? null : json_decode($row['recurrence_rule'], true, 512, JSON_THROW_ON_ERROR),
            'scope_counts' => $pendingScopeCounts,
        ];
    }

    public function editOccurrence(int $occurrenceId, array $data, array $actor): array
    {
        return $this->editOccurrenceData($occurrenceId, $data, $actor, false, false);
    }

    public function editOwnText(int $occurrenceId, array $data, array $actor): int
    {
        return $this->editOwnTextInternal($occurrenceId, $data, $actor, false);
    }

    private function editOwnTextInternal(
        int $occurrenceId,
        array $data,
        array $actor,
        bool $allowTeamOpponentChanges
    ): int
    {
        if (($actor['role'] ?? '') !== 'trainer') {
            throw new RuntimeException('Für diese Änderung fehlen die Rechte.');
        }
        $scope = (string) ($data['scope'] ?? 'one');
        if (!in_array($scope, ['one', 'future', 'all'], true)) {
            throw new RuntimeException('Änderungsumfang ungültig.');
        }
        foreach (['combined_title', 'private_notes', 'original_title', 'original_team_name', 'original_private_notes'] as $field) {
            if (!is_string($data[$field] ?? null)) {
                throw new RuntimeException('Die Textangaben sind ungültig.');
            }
            $data[$field] = str_replace(["\r\n", "\r"], "\n", $data[$field]);
        }
        if (array_key_exists('original_opponent', $data)) {
            if (!is_string($data['original_opponent'])) {
                throw new RuntimeException('Die Textangaben sind ungültig.');
            }
            $data['original_opponent'] = str_replace(["\r\n", "\r"], "\n", $data['original_opponent']);
        }
        $cabinLabels = $this->ownCabinLabels($data);
        $target = $this->occurrenceDetails($occurrenceId);
        if ($target === null || $target['status'] !== 'confirmed'
            || (int) $target['requested_by'] !== (int) $actor['id']) {
            throw new RuntimeException('Die bestätigte Buchung wurde nicht gefunden.');
        }

        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $groupId = (int) $target['group_id'];
            $this->pdo->prepare('SELECT id FROM booking_groups WHERE id = :id FOR UPDATE')
                ->execute(['id' => $groupId]);
            $target = $this->occurrenceDetails($occurrenceId, true);
            if ($target === null || $target['status'] !== 'confirmed'
                || (int) $target['group_id'] !== $groupId
                || (int) $target['requested_by'] !== (int) $actor['id']) {
                throw new RuntimeException('Die Buchung wurde inzwischen geändert. Bitte öffne sie erneut.');
            }
            if (str_replace(["\r\n", "\r"], "\n", $target['title']) !== $data['original_title']
                || str_replace(["\r\n", "\r"], "\n", (string) $target['team_name']) !== $data['original_team_name']
                || str_replace(["\r\n", "\r"], "\n", (string) $target['private_notes']) !== $data['original_private_notes']) {
                throw new RuntimeException('Die Texte wurden inzwischen geändert. Bitte öffne die Buchung erneut.');
            }
            if (!$allowTeamOpponentChanges && array_key_exists('original_opponent', $data)
                && str_replace(["\r\n", "\r"], "\n", (string) $target['opponent']) !== $data['original_opponent']) {
                throw new RuntimeException('Die Texte wurden inzwischen geändert. Bitte öffne die Buchung erneut.');
            }

            $structured = ($data['structured_text'] ?? '') === '1';
            $combined = trim($data['combined_title']);
            $originalCombined = implode(' – ', array_filter(
                [$target['team_name'], $target['title']],
                static fn($value): bool => $value !== null && $value !== ''
            ));
            $teamName = $allowTeamOpponentChanges ? null : $target['team_name'];
            $title = $combined;
            if ($structured) {
                if (!is_string($data['title'] ?? null)) {
                    throw new RuntimeException('Die Textangaben sind ungültig.');
                }
                $title = $data['title'];
                if ($allowTeamOpponentChanges) {
                    $data['event_type'] = $target['event_type'];
                    $data = $this->applyTeamSelection($data, $actor, $target);
                    if (isset($data['team_name']) && !is_string($data['team_name'])) {
                        throw new RuntimeException('Die Textangaben sind ungültig.');
                    }
                    $teamName = $data['team_name'] ?? null;
                }
            } elseif ($combined === $originalCombined) {
                $title = $target['title'];
            } elseif (in_array($target['event_type'], ['training', 'match', 'bus'], true)
                && str_contains($combined, ' – ') && $allowTeamOpponentChanges) {
                [$teamName, $title] = explode(' – ', $combined, 2);
                if (trim($title) === '' && $target['event_type'] !== 'bus') {
                    $teamName = null;
                    $title = $combined;
                }
            } elseif (!$allowTeamOpponentChanges && is_string($teamName) && $teamName !== ''
                && str_starts_with($combined, $teamName . ' – ')) {
                $title = substr($combined, strlen($teamName . ' – '));
            } elseif ($target['event_type'] === 'bus' && $combined === (string) $target['team_name']) {
                $title = '';
            }
            $teamName = $this->optionalText($teamName, 120);
            $title = $this->requiredTitle($title, $teamName !== null, $target['event_type'] === 'bus');
            if (!$allowTeamOpponentChanges
                && (array_key_exists('team_id', $data) || array_key_exists('team_name', $data)
                    || array_key_exists('opponent', $data))) {
                throw new RuntimeException(
                    'Mannschaft und Gegner können über „Texte ändern“ nicht angepasst werden. Bitte stelle eine Änderungsanfrage.'
                );
            }
            $titleChanged = $structured
                ? ($allowTeamOpponentChanges && $teamName !== $target['team_name'])
                    || $title !== $target['title']
                : $combined !== trim($originalCombined);
            $opponentChanged = false;
            $opponent = null;
            if ($allowTeamOpponentChanges && $structured
                && $target['event_type'] === 'match' && array_key_exists('opponent', $data)) {
                if (!is_string($data['opponent']) || !is_string($data['original_opponent'] ?? null)) {
                    throw new RuntimeException('Die Textangaben sind ungültig.');
                }
                if (str_replace(["\r\n", "\r"], "\n", (string) $target['opponent'])
                    !== str_replace(["\r\n", "\r"], "\n", $data['original_opponent'])) {
                    throw new RuntimeException('Die Texte wurden inzwischen geändert. Bitte öffne die Buchung erneut.');
                }
                $opponent = $this->optionalText($data['opponent'], 120);
                if ($opponent !== null && preg_match('/[^\s\p{Z}]/u', $opponent) !== 1) {
                    $opponent = null;
                }
                $opponentChanged = $opponent !== $target['opponent'];
            }
            $notes = $this->optionalText($data['private_notes'], 4000);
            $notesChanged = $notes !== $this->optionalText(
                str_replace(["\r\n", "\r"], "\n", (string) $target['private_notes']), 4000
            );
            $selected = $this->occurrencesForScope($groupId, $occurrenceId, $scope, true);
            $cabinChanges = [];
            if ($cabinLabels !== []) {
                $currentCabins = $this->pdo->prepare(
                    'SELECT cabin_id, label FROM booking_cabin_assignments WHERE occurrence_id = :id FOR UPDATE'
                );
                $currentCabins->execute(['id' => $occurrenceId]);
                $currentLabels = [];
                foreach ($currentCabins->fetchAll() as $cabin) {
                    $currentLabels[(int) $cabin['cabin_id']] = str_replace(["\r\n", "\r"], "\n", (string) $cabin['label']);
                }
                foreach ($cabinLabels as $cabinId => [$label, $original]) {
                    if (!array_key_exists($cabinId, $currentLabels) || $currentLabels[$cabinId] !== $original) {
                        throw new RuntimeException('Die Texte wurden inzwischen geändert. Bitte öffne die Buchung erneut.');
                    }
                    $label = $this->optionalText($label, 500);
                    if ($label !== $this->optionalText($original, 500)) {
                        $cabinChanges[$cabinId] = $label;
                    }
                }
            }
            $fields = [];
            $values = ['group_id' => $groupId];
            if ($titleChanged) {
                $fields[] = 'title = :title, team_name = :team_name';
                $values += ['title' => $title, 'team_name' => $teamName];
            }
            if ($opponentChanged) {
                $fields[] = 'opponent = :opponent';
                $values['opponent'] = $opponent;
            }
            if ($notesChanged) {
                $fields[] = 'private_notes = :private_notes';
                $values['private_notes'] = $notes;
            }
            if ($fields !== []) {
                $update = $this->pdo->prepare(
                    'UPDATE booking_occurrences SET ' . implode(', ', $fields)
                    . " WHERE id = :id AND group_id = :group_id AND status = 'confirmed'"
                );
                foreach ($selected as $id) {
                    $update->execute($values + ['id' => $id]);
                }
            }
            if ($cabinChanges !== []) {
                $updateCabin = $this->pdo->prepare(
                    "UPDATE booking_cabin_assignments bca
                     JOIN booking_occurrences o ON o.id = bca.occurrence_id
                     SET bca.label = :label
                     WHERE bca.occurrence_id = :id AND bca.cabin_id = :cabin_id
                        AND o.group_id = :group_id AND o.status = 'confirmed'"
                );
                foreach ($selected as $id) {
                    foreach ($cabinChanges as $cabinId => $label) {
                        $updateCabin->execute([
                            'label' => $label, 'id' => $id, 'cabin_id' => $cabinId, 'group_id' => $groupId,
                        ]);
                    }
                }
            }
            if ($ownTransaction) {
                $this->pdo->commit();
            }
            return count($selected);
        } catch (Throwable $exception) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @return array<int, array{0: string, 1: string}> cabin ID => [new label, original label]
     */
    private function ownCabinLabels(array $data): array
    {
        $labels = $data['cabin_labels'] ?? [];
        $originals = $data['original_cabin_labels'] ?? [];
        if (!is_array($labels) || !is_array($originals)) {
            throw new RuntimeException('Die Kabinentexte sind ungültig.');
        }
        $result = [];
        foreach ($labels as $cabinId => $label) {
            $id = filter_var($cabinId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || !is_string($label) || !is_string($originals[$cabinId] ?? null)) {
                throw new RuntimeException('Die Kabinentexte sind ungültig.');
            }
            $result[$id] = [
                str_replace(["\r\n", "\r"], "\n", $label),
                str_replace(["\r\n", "\r"], "\n", $originals[$cabinId]),
            ];
        }
        return $result;
    }

    private function changeSnapshot(array $target, string $scope, bool $forUpdate = false): array
    {
        $ids = $this->occurrencesForScope((int) $target['group_id'], (int) $target['id'], $scope, true);
        $assignments = $this->pdo->prepare(
            'SELECT id, resource_id, status FROM booking_resource_assignments
             WHERE occurrence_id = :id ORDER BY id' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $cabins = $this->pdo->prepare(
            'SELECT cabin_id, label FROM booking_cabin_assignments
             WHERE occurrence_id = :id ORDER BY cabin_id' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $items = [];
        foreach ($ids as $id) {
            $row = $this->occurrenceDetails($id, $forUpdate);
            if ($row === null || $row['status'] !== 'confirmed'
                || (int) $row['group_id'] !== (int) $target['group_id']) {
                throw new RuntimeException('Die Buchung wurde inzwischen geändert. Bitte öffne sie erneut.');
            }
            $assignments->execute(['id' => $id]);
            $resources = $assignments->fetchAll();
            $cabins->execute(['id' => $id]);
            $items[] = [
                'id' => (int) $id, 'number' => (int) $row['occurrence_no'],
                'event_type' => $row['event_type'], 'starts_at' => $row['starts_at'],
                'ends_at' => $row['ends_at'], 'game_start_time' => $row['game_start_time'],
                'status' => $row['status'],
                'resources' => $resources, 'cabins' => $cabins->fetchAll(),
            ];
        }
        return [
            'group_id' => (int) $target['group_id'],
            'target_id' => (int) $target['id'],
            'requester_id' => (int) $target['requested_by'],
            'recurrence_rule' => $target['recurrence_rule'],
            'occurrences' => $items,
        ];
    }

    private function snapshotHash(array $snapshot): string
    {
        return hash('sha256', json_encode($this->snapshotWithoutCabinLabels($snapshot), JSON_THROW_ON_ERROR));
    }

    /**
     * Trainers may edit cabin labels directly, like titles and notes, so labels
     * must not invalidate an open change request.
     */
    private function snapshotWithoutCabinLabels(array $snapshot): array
    {
        foreach ($snapshot['occurrences'] ?? [] as $index => $occurrence) {
            foreach ($occurrence['cabins'] ?? [] as $cabinIndex => $cabin) {
                unset($snapshot['occurrences'][$index]['cabins'][$cabinIndex]['label']);
            }
        }
        return $snapshot;
    }

    private function withCurrentCabinLabels(array $snapshot): array
    {
        $ids = array_values(array_unique(array_map(
            static fn(array $occurrence): int => (int) $occurrence['id'],
            $snapshot['occurrences'] ?? []
        )));
        if ($ids === []) {
            return $snapshot;
        }
        $statement = $this->pdo->prepare(
            'SELECT occurrence_id, cabin_id, label FROM booking_cabin_assignments
             WHERE occurrence_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $statement->execute($ids);
        $labels = [];
        foreach ($statement->fetchAll() as $row) {
            $labels[(int) $row['occurrence_id']][(int) $row['cabin_id']] = $row['label'];
        }
        foreach ($snapshot['occurrences'] as $index => $occurrence) {
            foreach ($occurrence['cabins'] ?? [] as $cabinIndex => $cabin) {
                $current = $labels[(int) $occurrence['id']] ?? [];
                if (array_key_exists((int) $cabin['cabin_id'], $current)) {
                    $snapshot['occurrences'][$index]['cabins'][$cabinIndex]['label'] = $current[(int) $cabin['cabin_id']];
                }
            }
        }
        return $snapshot;
    }

    private function changeRequestVersion(?array $request): string
    {
        return hash('sha256', json_encode($request === null ? null : [
            'id' => (int) $request['id'], 'kind' => $request['kind'],
            'scope' => $request['scope'], 'status' => $request['status'],
            'payload' => json_decode($request['payload'], true, 512, JSON_THROW_ON_ERROR),
            'snapshot' => json_decode($request['snapshot'], true, 512, JSON_THROW_ON_ERROR),
        ], JSON_THROW_ON_ERROR));
    }

    public function requestConfirmedChange(int $occurrenceId, array $data, array $actor, bool $cancel = false): array
    {
        if (($actor['role'] ?? '') !== 'trainer') {
            throw new RuntimeException('Für Änderungsanfragen fehlen die Rechte.');
        }
        $scope = $cancel ? 'one' : (string) ($data['scope'] ?? 'one');
        if (!in_array($scope, ['one', 'future', 'all'], true)) {
            throw new RuntimeException('Änderungsumfang ungültig.');
        }
        $target = $this->occurrenceDetails($occurrenceId);
        if ($target === null || $target['status'] !== 'confirmed'
            || (int) $target['requested_by'] !== (int) $actor['id']) {
            throw new RuntimeException('Die bestätigte Buchung wurde nicht gefunden.');
        }
        if ($cancel && $target['event_type'] !== 'match') {
            throw new RuntimeException('Nur Spiele benötigen eine Stornierungsanfrage.');
        }
        if (!$cancel) {
            $data = $this->applyTeamSelection($data, $actor, $target);
        }
        $input = $cancel ? null : $this->validateBookingInput($data, $actor, (string) $target['event_type']);
        $this->pdo->beginTransaction();
        try {
            $groupId = (int) $target['group_id'];
            $this->pdo->prepare('SELECT id FROM booking_groups WHERE id = :id FOR UPDATE')
                ->execute(['id' => $groupId]);
            $target = $this->occurrenceDetails($occurrenceId, true);
            if ($target === null || $target['status'] !== 'confirmed'
                || (int) $target['group_id'] !== $groupId
                || (int) $target['requested_by'] !== (int) $actor['id']) {
                throw new RuntimeException('Die Buchung wurde inzwischen geändert. Bitte öffne sie erneut.');
            }
            if (!$cancel) {
                $data = $this->applyTeamSelection($data, $actor, $target);
                // Ein nicht übermittelter Gegner bleibt erhalten; nur ein leerer Wert entfernt ihn.
                $input = $this->validateBookingInput(
                    $data + ['opponent' => $target['opponent']], $actor, (string) $target['event_type']
                );
            }
            $snapshot = $this->changeSnapshot($target, $scope, true);
            if (!$cancel && (!is_string($data['change_snapshot'] ?? null)
                || !hash_equals($this->snapshotHash($snapshot), $data['change_snapshot']))) {
                throw new RuntimeException('Die Buchung wurde inzwischen geändert. Bitte öffne sie erneut.');
            }
            $pending = true;
            $payload = [];
            if (!$cancel) {
                $selected = array_column($snapshot['occurrences'], 'id');
                $this->lockOccurrenceResources($selected, $input['resource_ids']);
                $locked = $this->loadActiveResources($input['resource_ids'], true);
                $this->ensureTrainerPitchChoices($locked, $actor);
                [$schedule, $ruleChanged] = $this->editedSchedule($target, $selected, $input, false, true);
                $targetResources = [];
                foreach ($snapshot['occurrences'] as $item) {
                    if ($item['id'] === $occurrenceId) {
                        foreach ($item['resources'] as $resource) {
                            if ($resource['status'] === 'confirmed') {
                                $targetResources[] = (int) $resource['resource_id'];
                            }
                        }
                    }
                }
                sort($targetResources);
                $newResources = $input['resource_ids'];
                sort($newResources);
                $pending = $ruleChanged || $input['details']['event_type'] !== $target['event_type']
                    || Recurrence::toDatabase($input['start']) !== $target['starts_at']
                    || Recurrence::toDatabase($input['end']) !== $target['ends_at']
                    || $input['details']['game_start_time'] !== $target['game_start_time']
                    || $input['details']['team_name'] !== $target['team_name']
                    || $input['details']['opponent'] !== $target['opponent']
                    || $newResources !== $targetResources;
                $currentCombined = implode(' – ', array_filter(
                    [$target['team_name'], $target['title']],
                    static fn($value): bool => $value !== null && $value !== ''
                ));
                if (($data['structured_text'] ?? '') === '1'
                    || trim((string) ($data['combined_title'] ?? '')) !== $currentCombined
                    || str_replace(["\r\n", "\r"], "\n", (string) ($data['private_notes'] ?? ''))
                        !== str_replace(["\r\n", "\r"], "\n", (string) $target['private_notes'])
                    || $this->ownCabinLabels($data) !== []) {
                    $textData = $data;
                    if ($pending) {
                        $textData['team_id'] = !empty($target['team_name']) ? 'existing' : '';
                        $textData['team_name'] = $target['team_name'];
                        $textData['opponent'] = $target['opponent'] ?? '';
                        $textData['original_opponent'] = $target['opponent'] ?? '';
                    }
                    $this->editOwnTextInternal($occurrenceId, $textData, $actor, true);
                } elseif (str_replace(["\r\n", "\r"], "\n", (string) ($data['original_title'] ?? ''))
                        !== str_replace(["\r\n", "\r"], "\n", $target['title'])
                    || str_replace(["\r\n", "\r"], "\n", (string) ($data['original_team_name'] ?? ''))
                        !== str_replace(["\r\n", "\r"], "\n", (string) $target['team_name'])
                    || str_replace(["\r\n", "\r"], "\n", (string) ($data['original_private_notes'] ?? ''))
                        !== str_replace(["\r\n", "\r"], "\n", (string) $target['private_notes'])) {
                    throw new RuntimeException('Die Texte wurden inzwischen geändert. Bitte öffne die Buchung erneut.');
                }
                $payload = [
                    'event_type' => $input['details']['event_type'], 'resource_mode' => $input['resource_mode'],
                    'resource_ids' => $input['resource_ids'],
                    'starts_at' => $input['start']->format('Y-m-d\TH:i'),
                    'ends_at' => $input['end']->format('Y-m-d\TH:i'),
                    'game_start_time' => $input['details']['game_start_time'] === null
                        ? null : substr($input['details']['game_start_time'], 0, 5),
                    'team_name' => $input['details']['team_name'],
                    'opponent' => $input['details']['opponent'],
                    'scope' => $scope,
                    'proposed_count' => count($schedule),
                    'first_start' => $schedule[0]['start']->format('Y-m-d\TH:i'),
                    'last_start' => $schedule[count($schedule) - 1]['start']->format('Y-m-d\TH:i'),
                    'proposed_occurrences' => array_map(
                        static fn(array $item): array => [
                            'starts_at' => $item['start']->format('Y-m-d\TH:i'),
                            'ends_at' => $item['end']->format('Y-m-d\TH:i'),
                        ],
                        $schedule
                    ),
                ];
                if ($input['rule'] === null) {
                    $payload['frequency'] = 'none';
                } else {
                    $payload += $input['rule'];
                }
            } else {
                $original = $snapshot['occurrences'][0];
                $resourceIds = array_values(array_map(
                    static fn(array $resource): int => (int) $resource['resource_id'],
                    array_filter(
                        $original['resources'],
                        static fn(array $resource): bool => $resource['status'] === 'confirmed'
                    )
                ));
                $zone = new DateTimeZone('Europe/Berlin');
                $payload = [
                    'event_type' => $target['event_type'],
                    'team_name' => $target['team_name'],
                    'opponent' => $target['opponent'],
                    'resource_ids' => $resourceIds,
                    'starts_at' => Recurrence::fromDatabase($target['starts_at'])->setTimezone($zone)->format('Y-m-d\TH:i'),
                    'ends_at' => Recurrence::fromDatabase($target['ends_at'])->setTimezone($zone)->format('Y-m-d\TH:i'),
                    'game_start_time' => $target['game_start_time'] === null
                        ? null : substr($target['game_start_time'], 0, 5),
                    'frequency' => 'none',
                ];
            }
            $payload['original_title'] = $target['title'];
            $payload['original_team_name'] = $target['team_name'];
            $existing = $this->pdo->prepare(
                "SELECT id, kind, scope, status, payload, snapshot FROM booking_change_requests
                 WHERE occurrence_id = :id AND status = 'pending' FOR UPDATE"
            );
            $existing->execute(['id' => $occurrenceId]);
            $previous = $existing->fetch();
            if (!$cancel && (!is_string($data['pending_version'] ?? null)
                || !hash_equals($this->changeRequestVersion($previous === false ? null : $previous), $data['pending_version']))) {
                throw new RuntimeException('Die offene Anfrage wurde inzwischen geändert. Bitte öffne die Buchung erneut.');
            }
            if ($pending) {
                $save = $this->pdo->prepare(
                    "INSERT INTO booking_change_requests (occurrence_id, requester_id, kind, scope, payload, snapshot, status)
                     VALUES (:occurrence_id, :requester_id, :kind, :scope, :payload, :snapshot, 'pending')
                     ON DUPLICATE KEY UPDATE requester_id = VALUES(requester_id), kind = VALUES(kind),
                        scope = VALUES(scope), payload = VALUES(payload), snapshot = VALUES(snapshot),
                        status = 'pending', rejection_reason = NULL, updated_at = CURRENT_TIMESTAMP"
                );
                $save->execute([
                    'occurrence_id' => $occurrenceId, 'requester_id' => $actor['id'],
                    'kind' => $cancel ? 'cancel' : 'change', 'scope' => $scope,
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                ]);
            }
            $details = $pending ? $this->requestNotificationDetails($occurrenceId) : null;
            if ($details !== null && !$cancel) {
                $proposed = $details;
                $proposed['event_type'] = $input['details']['event_type'];
                foreach ($this->bookingTypes->all() as $type) {
                    if ($type['code'] === $proposed['event_type']) {
                        $proposed['type_name'] = $type['name'];
                        break;
                    }
                }
                $futureSchedule = array_values(array_filter(
                    $schedule,
                    static fn(array $occurrence): bool => $occurrence['start'] > new DateTimeImmutable('now', new DateTimeZone('UTC'))
                ));
                $firstProposed = $futureSchedule[0] ?? $schedule[0];
                $proposed['starts_at'] = Recurrence::toDatabase($firstProposed['start']);
                $proposed['ends_at'] = Recurrence::toDatabase($firstProposed['end']);
                $proposed['game_start_time'] = $input['details']['game_start_time'];
                $proposed['team_name'] = $input['details']['team_name'];
                $proposed['opponent'] = $input['details']['opponent'];
                $proposed['resource_names'] = implode(', ', array_column($locked, 'name'));
                $proposed['recurrence_rule'] = $input['rule'] === null
                    ? null : json_encode($input['rule'], JSON_THROW_ON_ERROR);
                $proposed = $this->notificationSeriesDetails($proposed, count($futureSchedule));
                $proposed['proposed_changes'] = $this->requestEmailDetails($proposed, false)['text'];
                $proposed['impact_at'] = $proposed['starts_at'];
                $details = $proposed;
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        if ($details !== null) {
            $details['change_kind'] = $cancel ? 'cancel' : 'change';
        }
        return [
            'pending' => $pending,
            'existing_pending' => !$pending && $previous !== false,
            'updated' => $pending ? count($schedule ?? [1]) : 1,
            'mail_errors' => $details === null ? [] : $this->notifyApprovers(
                $previous !== false && $previous['status'] === 'pending' ? 'updated' : 'created',
                $occurrenceId,
                $details
            ),
        ];
    }

    public function teamAppointments(array $actor, int $page = 1, int $pageSize = 10): array
    {
        $pageSize = max(1, min(50, $pageSize));
        $count = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT o.id)
             FROM user_teams ut
             JOIN teams t ON t.id = ut.team_id
             JOIN booking_occurrences o ON o.team_name = t.name
             JOIN booking_resource_assignments a ON a.occurrence_id = o.id
             WHERE ut.user_id = :user_id
               AND a.status IN ('confirmed', 'pending')
               AND o.status IN ('confirmed', 'pending')"
        );
        $count->execute(['user_id' => $actor['id']]);
        $total = (int) $count->fetchColumn();
        $pageCount = max(1, (int) ceil($total / $pageSize));
        $page = min(max(1, $page), $pageCount);
        $offset = ($page - 1) * $pageSize;

        $statement = $this->pdo->prepare(
            "SELECT o.id AS occurrence_id, o.group_id, o.team_name, o.event_type, o.title, o.opponent,
                    o.starts_at, o.ends_at,
                    COALESCE(bt.name, CASE WHEN o.event_type = 'bus' THEN 'Fahrzeugbuchung' ELSE 'Buchung' END) AS type_name,
                    CASE WHEN SUM(a.status = 'pending') > 0 OR o.status = 'pending'
                         THEN 'pending' ELSE 'confirmed' END AS appointment_status,
                    GROUP_CONCAT(DISTINCT r.name ORDER BY r.name SEPARATOR ', ') AS resource_names,
                    MIN(rc.code) AS resource_type
             FROM user_teams ut
             JOIN teams t ON t.id = ut.team_id
             JOIN booking_occurrences o ON o.team_name = t.name
             JOIN booking_resource_assignments a ON a.occurrence_id = o.id
             JOIN resources r ON r.id = a.resource_id
             JOIN resource_categories rc ON rc.id = r.category_id
             LEFT JOIN booking_types bt ON bt.code = o.event_type
             WHERE ut.user_id = :user_id
               AND a.status IN ('confirmed', 'pending')
               AND o.status IN ('confirmed', 'pending')
             GROUP BY o.id, o.group_id, o.team_name, o.event_type, o.title, o.opponent,
                      o.starts_at, o.ends_at, o.status, bt.name
             ORDER BY o.starts_at, o.id
             LIMIT :page_size OFFSET :offset"
        );
        $statement->bindValue(':user_id', (int) $actor['id'], PDO::PARAM_INT);
        $statement->bindValue(':page_size', $pageSize, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();

        return [
            'items' => $statement->fetchAll(),
            'total' => $total,
            'page' => $page,
            'page_count' => $pageCount,
            'page_size' => $pageSize,
        ];
    }

    public function changeRequests(array $actor, bool $includeClosed = false): array
    {
        $staff = in_array($actor['role'], ['admin', 'manager'], true);
        if (!$staff && ($actor['role'] ?? '') !== 'trainer') {
            throw new RuntimeException('Für die Anfragen fehlen die Rechte.');
        }
        $sql = "SELECT cr.*, u.name AS requester_name, o.event_type AS original_event_type, o.title, o.team_name, o.opponent
                FROM booking_change_requests cr LEFT JOIN users u ON u.id = cr.requester_id
                LEFT JOIN booking_occurrences o ON o.id = cr.occurrence_id
                WHERE cr.kind IN ('change', 'cancel') AND " . ($staff ? '1 = 1' : 'cr.requester_id = :user_id')
            . ($includeClosed ? '' : " AND cr.status = 'pending'")
            . ' ORDER BY cr.updated_at DESC, cr.id DESC';
        $statement = $this->pdo->prepare($sql);
        $statement->execute($staff ? [] : ['user_id' => $actor['id']]);
        $rows = $statement->fetchAll();
        $resourceName = $this->pdo->prepare('SELECT name FROM resources WHERE id = :id');
        $typeNames = array_column($this->bookingTypes->all(), 'name', 'code');
        $typeNames['bus'] = 'Fahrzeug';
        foreach ($rows as &$row) {
            $row['version'] = $this->changeRequestVersion($row);
            $row['payload'] = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            $row['snapshot'] = $this->withCurrentCabinLabels(
                json_decode($row['snapshot'], true, 512, JSON_THROW_ON_ERROR)
            );
            $row['original'] = $row['snapshot']['occurrences'][0] ?? null;
            foreach ($row['snapshot']['occurrences'] as $occurrence) {
                if ((int) $occurrence['id'] === (int) ($row['snapshot']['target_id'] ?? $row['occurrence_id'])) {
                    $row['original'] = $occurrence;
                }
            }
            $row['resource_names'] = [];
            foreach ($row['payload']['resource_ids'] ?? [] as $id) {
                $resourceName->execute(['id' => $id]);
                $row['resource_names'][] = $resourceName->fetchColumn() ?: 'Gelöschte Ressource';
            }
            $row['original_resource_names'] = [];
            foreach ($row['original']['resources'] ?? [] as $resource) {
                if ($resource['status'] !== 'confirmed') {
                    continue;
                }
                $resourceName->execute(['id' => $resource['resource_id']]);
                $row['original_resource_names'][] = $resourceName->fetchColumn() ?: 'Gelöschte Ressource';
            }
            $originalType = $row['original']['event_type'] ?? '';
            $proposedType = $row['payload']['event_type'] ?? '';
            $row['original_type_name'] = $typeNames[$originalType] ?? $originalType;
            $row['proposed_type_name'] = $typeNames[$proposedType] ?? $proposedType;
        }
        unset($row);
        return $rows;
    }

    public function deleteOwnChangeRequest(int $requestId, string $version, array $actor): void
    {
        if (($actor['role'] ?? '') !== 'trainer') {
            throw new RuntimeException('Für das Löschen der Änderungsanfrage fehlen die Rechte.');
        }
        $lookup = $this->pdo->prepare(
            "SELECT id, snapshot FROM booking_change_requests
             WHERE id = :id AND requester_id = :requester_id AND kind IN ('change', 'cancel') AND status = 'pending'"
        );
        $lookup->execute(['id' => $requestId, 'requester_id' => $actor['id']]);
        $request = $lookup->fetch();
        if ($request === false) {
            throw new RuntimeException('Die offene Änderungsanfrage wurde nicht gefunden.');
        }
        $snapshot = json_decode($request['snapshot'], true, 512, JSON_THROW_ON_ERROR);
        $groupId = (int) $snapshot['group_id'];

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM booking_groups WHERE id = :id FOR UPDATE')
                ->execute(['id' => $groupId]);
            $statement = $this->pdo->prepare(
                "SELECT * FROM booking_change_requests
                 WHERE id = :id AND requester_id = :requester_id AND kind IN ('change', 'cancel') AND status = 'pending'
                 FOR UPDATE"
            );
            $statement->execute(['id' => $requestId, 'requester_id' => $actor['id']]);
            $request = $statement->fetch();
            if ($request === false) {
                throw new RuntimeException('Die Änderungsanfrage ist nicht mehr offen.');
            }
            if (!hash_equals($this->changeRequestVersion($request), $version)) {
                throw new RuntimeException('Die Änderungsanfrage wurde inzwischen geändert. Bitte öffne sie erneut.');
            }
            $this->pdo->prepare('DELETE FROM booking_change_requests WHERE id = :id')->execute(['id' => $requestId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        if ($request['occurrence_id'] !== null) {
            $this->notifications->cancelPendingActionNotifications((int) $request['occurrence_id'], 'change');
        }
    }

    public function decideConfirmedChange(
        int $requestId,
        array $actor,
        bool $approve,
        string $reason,
        string $version,
        bool $spielplusCreate = false,
        bool $officialReferee = false,
        bool $spielplusCancel = false
    ): array
    {
        if (!in_array($actor['role'], ['admin', 'manager'], true)) {
            throw new RuntimeException('Für Entscheidungen fehlen die Rechte.');
        }
        $reason = trim($reason);
        $changeNotification = null;
        if (!$approve && ($reason === '' || preg_match('/[^\s\p{Z}]/u', $reason) !== 1 || mb_strlen($reason) > 500)) {
            throw new RuntimeException('Bitte gib eine Begründung mit höchstens 500 Zeichen an.');
        }
        $lookup = $this->pdo->prepare('SELECT * FROM booking_change_requests WHERE id = :id');
        $lookup->execute(['id' => $requestId]);
        $request = $lookup->fetch();
        if ($request === false) {
            throw new RuntimeException('Die Änderungsanfrage wurde nicht gefunden.');
        }
        $snapshot = json_decode($request['snapshot'], true, 512, JSON_THROW_ON_ERROR);
        $spielplusErrors = [];
        $this->pdo->beginTransaction();
        try {
            $lockedGroupId = (int) $snapshot['group_id'];
            $this->pdo->prepare('SELECT id FROM booking_groups WHERE id = :id FOR UPDATE')
                ->execute(['id' => $lockedGroupId]);
            $statement = $this->pdo->prepare('SELECT * FROM booking_change_requests WHERE id = :id FOR UPDATE');
            $statement->execute(['id' => $requestId]);
            $request = $statement->fetch();
            if ($request === false || $request['status'] !== 'pending') {
                throw new RuntimeException('Die Anfrage ist nicht mehr offen.');
            }
            if (!hash_equals($this->changeRequestVersion($request), $version)) {
                throw new RuntimeException('Die Anfrage wurde inzwischen geändert. Bitte öffne sie erneut.');
            }
            $snapshot = json_decode($request['snapshot'], true, 512, JSON_THROW_ON_ERROR);
            if ((int) $snapshot['group_id'] !== $lockedGroupId) {
                throw new RuntimeException('Die Anfrage wurde inzwischen geändert. Bitte öffne sie erneut.');
            }
            $target = $request['occurrence_id'] === null ? null
                : $this->occurrenceDetails((int) $request['occurrence_id'], true);
            $details = $target === null
                ? $this->deletedChangeNotificationDetails($request, $snapshot)
                : $this->requestNotificationDetails((int) $request['occurrence_id']);
            if ($approve) {
                if ($target === null || $target['status'] !== 'confirmed'
                    || (int) $target['group_id'] !== (int) $snapshot['group_id']
                    || (int) $target['requested_by'] !== (int) $request['requester_id']
                    || $this->snapshotWithoutCabinLabels($this->changeSnapshot($target, $request['scope'], true))
                        != $this->snapshotWithoutCabinLabels($snapshot)) {
                    throw new RuntimeException('Die Buchung wurde inzwischen geändert. Bitte die Anfrage erneut stellen.');
                }
                if ($request['kind'] === 'cancel') {
                    if ($target['event_type'] === 'match') {
                        if ($spielplusCancel && trim((string) ($target['opponent'] ?? '')) !== '') {
                            try {
                                if (!$this->spielplusNotifications->enqueueCancellation(
                                    $details ?? $target,
                                    (int) $target['id']
                                )) {
                                    $spielplusErrors[] = 'SpielPlus-Mail konnte nicht vorgemerkt werden: Ansprechpartner fehlt.';
                                }
                            } catch (Throwable $exception) {
                                $spielplusErrors[] = 'SpielPlus-Mail konnte nicht vorgemerkt werden: '
                                    . $exception->getMessage();
                            }
                        } else {
                            $this->spielplusNotifications->discardPending((int) $target['id']);
                        }
                    }
                    $ids = $this->pdo->prepare('SELECT id FROM booking_resource_assignments WHERE occurrence_id = :id FOR UPDATE');
                    $ids->execute(['id' => $target['id']]);
                    $this->deleteOverrideReferences(array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN)));
                    $this->pdo->prepare('DELETE FROM booking_occurrences WHERE id = :id')->execute(['id' => $target['id']]);
                    $remaining = $this->pdo->prepare('SELECT COUNT(*) FROM booking_occurrences WHERE group_id = :id');
                    $remaining->execute(['id' => $target['group_id']]);
                    if ((int) $remaining->fetchColumn() === 0) {
                        $this->pdo->prepare('DELETE FROM booking_groups WHERE id = :id')
                            ->execute(['id' => $target['group_id']]);
                    }
                } else {
                    $payload = json_decode($request['payload'], true, 512, JSON_THROW_ON_ERROR);
                    $payload['title'] = $target['title'];
                    if (!array_key_exists('team_name', $payload)) {
                        $payload['team_name'] = $target['team_name'];
                    }
                    if (!array_key_exists('opponent', $payload)) {
                        $payload['opponent'] = $target['opponent'];
                    }
                    $payload['private_notes'] = $target['private_notes'];
                    $payload['spielplus_create'] = $spielplusCreate ? '1' : '0';
                    $payload['official_referee'] = $officialReferee ? '1' : '0';
                    $spielplusRemoval = $spielplusCancel
                        && $target['event_type'] === 'match'
                        && trim((string) ($target['opponent'] ?? '')) !== ''
                        && (($payload['event_type'] ?? '') !== 'match'
                            || trim((string) ($payload['opponent'] ?? '')) === '');
                    $editResult = $this->editOccurrenceData((int) $target['id'], $payload, $actor, false, false, true);
                    $changeNotification = $editResult['notification_delivery'] ?? null;
                    if ($spielplusRemoval) {
                        try {
                            if (!$this->spielplusNotifications->enqueueCancellation(
                                $details ?? $target,
                                (int) $target['id']
                            )) {
                                $spielplusErrors[] = 'SpielPlus-Mail konnte nicht vorgemerkt werden: Ansprechpartner fehlt.';
                            }
                        } catch (Throwable $exception) {
                            $spielplusErrors[] = 'SpielPlus-Mail konnte nicht vorgemerkt werden: '
                                . $exception->getMessage();
                        }
                    }
                }
            }
            $this->pdo->prepare(
                'UPDATE booking_change_requests SET status = :status, rejection_reason = :reason WHERE id = :id'
            )->execute([
                'status' => $approve ? 'approved' : 'rejected',
                'reason' => $approve ? null : $reason, 'id' => $requestId,
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        $beforeDetails = $details;
        if ($details !== null && isset($details['id'])) {
            $this->notifications->cancelPendingActionNotifications((int) $details['id'], 'change');
            if ($approve) {
                $details = $this->requestNotificationDetails((int) $details['id']) ?? $details;
            }
        }
        if ($details !== null) {
            $details['change_kind'] = $request['kind'];
        }
        $mailErrors = array_merge($spielplusErrors, $details === null ? []
            : ($approve && $changeNotification !== null
                ? $this->notifyRequesterOfApprovedChange($details, $changeNotification)
                : $this->notifyRequesterOfRequest($details, $approve ? 'freigegeben' : 'abgelehnt', $reason)));
        if ($approve && $changeNotification !== null) {
            $mailErrors = array_merge($mailErrors, $this->notifyTeamTrainers(
                $changeNotification['details'],
                $changeNotification['heading'],
                $changeNotification['body'],
                $changeNotification['impact_at'],
                $changeNotification['target_occurrence_id'],
                (int) ($beforeDetails['requester_id'] ?? 0)
            ));
        } elseif ($approve && $request['kind'] === 'cancel' && $beforeDetails !== null) {
            $mailErrors = array_merge($mailErrors, $this->notifyTeamTrainers(
                $beforeDetails,
                'Buchung storniert',
                $this->bookingNoticeBody($beforeDetails, 'Die Buchung wurde storniert.'),
                (string) $beforeDetails['starts_at'],
                null,
                (int) ($beforeDetails['requester_id'] ?? 0)
            ));
        } elseif ($approve && $beforeDetails !== null && $details !== null
            && $this->notificationDetailsChanged($beforeDetails, $details)) {
            $changeSummary = $this->bookingChangeSummary([['before' => $beforeDetails, 'after' => $details]]);
            $details['previous_team_name'] = $beforeDetails['team_name'] ?? '';
            $mailErrors = array_merge($mailErrors, $this->notifyTeamTrainers(
                $details,
                'Buchung geändert',
                $this->bookingNoticeBody(
                    $details,
                    'Deine Änderungsanfrage wurde freigegeben. Geändert haben sich (alt → neu):',
                    false,
                    [['Änderungen', $changeSummary]]
                ),
                (string) $details['starts_at'],
                isset($details['id']) ? (int) $details['id'] : null,
                (int) ($details['requester_id'] ?? 0)
            ));
        }
        return ['mail_errors' => $mailErrors];
    }

    private function deletedChangeNotificationDetails(array $request, array $snapshot): ?array
    {
        $userQuery = $this->pdo->prepare('SELECT id, name, email, status FROM users WHERE id = :id');
        $userQuery->execute(['id' => $request['requester_id']]);
        $user = $userQuery->fetch();
        $item = null;
        foreach ($snapshot['occurrences'] as $occurrence) {
            if ((int) $occurrence['id'] === (int) ($snapshot['target_id'] ?? 0)) {
                $item = $occurrence;
                break;
            }
        }
        if ($user === false || $item === null) {
            return null;
        }
        $payload = json_decode($request['payload'], true, 512, JSON_THROW_ON_ERROR);
        $types = array_column($this->bookingTypes->all(), 'name', 'code');
        $resourceQuery = $this->pdo->prepare('SELECT name FROM resources WHERE id = :id');
        $resourceNames = [];
        foreach ($item['resources'] as $resource) {
            if ($resource['status'] === 'confirmed') {
                $resourceQuery->execute(['id' => $resource['resource_id']]);
                $resourceNames[] = $resourceQuery->fetchColumn() ?: 'Gelöschte Ressource';
            }
        }
        return [
            'event_type' => $item['event_type'], 'type_name' => $types[$item['event_type']] ?? $item['event_type'],
            'title' => $payload['original_title'] ?? 'Gelöschter Termin',
            'team_name' => $payload['original_team_name'] ?? null, 'private_notes' => null,
            'starts_at' => $item['starts_at'], 'ends_at' => $item['ends_at'],
            'recurrence_rule' => $snapshot['recurrence_rule'], 'resource_names' => implode(', ', $resourceNames),
            'cabin_names' => '', 'requester_id' => $user['id'], 'requester_name' => $user['name'],
            'requester_email' => $user['email'], 'requester_status' => $user['status'],
        ];
    }

    public function editPendingRequest(
        int $occurrenceId, array $data, array $actor, bool $approve = false
    ): array {
        if ($approve && !in_array($actor['role'], ['admin', 'manager'], true)) {
            throw new RuntimeException('Für Freigaben fehlen die Rechte.');
        }

        return $this->editOccurrenceData($occurrenceId, $data, $actor, true, $approve);
    }

    public function previewRecurrence(array $data, array $actor): string
    {
        $start = Recurrence::parseLocalDateTime((string) ($data['starts_at'] ?? ''));
        $end = Recurrence::parseLocalDateTime((string) ($data['ends_at'] ?? ''));
        if ($end <= $start) {
            throw new RuntimeException('Bitte gib einen gültigen Beginn und ein gültiges Ende an.');
        }
        $input = ['start' => $start, 'end' => $end, 'rule' => $this->recurrenceRule($data, false, $start)];
        $id = $data['occurrence_id'] ?? '';
        if ($id === '') {
            $schedule = Recurrence::generate($start, $end, $input['rule']);
        } else {
            $occurrenceId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($occurrenceId === false) {
                throw new RuntimeException('Die Buchung ist ungültig.');
            }
            $scope = (string) ($data['scope'] ?? 'one');
            if (!in_array($scope, ['one', 'future', 'all'], true)) {
                throw new RuntimeException('Änderungsumfang ungültig.');
            }
            $requestEdit = ($data['mode'] ?? '') === 'request-edit';
            $target = $this->occurrenceDetails($occurrenceId);
            if ($requestEdit) {
                $isStaff = in_array($actor['role'], ['admin', 'manager'], true);
                if ($target === null || $target['status'] !== 'pending'
                    || (!$isStaff && ($actor['role'] !== 'trainer'
                        || (int) $target['requested_by'] !== (int) $actor['id']))) {
                    throw new RuntimeException('Die offene Buchungsanfrage wurde nicht gefunden.');
                }
            } elseif ($target === null || $target['status'] !== 'confirmed'
                || (!in_array($actor['role'], ['admin', 'manager'], true)
                    && (($actor['role'] ?? '') !== 'trainer'
                        || (int) $target['requested_by'] !== (int) $actor['id']))) {
                throw new RuntimeException('Der bestätigte Termin wurde nicht gefunden.');
            }
            $selected = $this->occurrencesForScope(
                (int) $target['group_id'], $occurrenceId, $scope, !$requestEdit, false, $requestEdit
            );
            [$schedule] = $this->editedSchedule($target, $selected, $input, $requestEdit, false);
        }

        $last = max(array_map(static fn(array $occurrence): \DateTimeImmutable => $occurrence['start'], $schedule));
        return $last->format('Y-m-d');
    }

    private function editedSchedule(array $target, array $selected, array &$input, bool $requestEdit, bool $forUpdate): array
    {
        $oldRule = $target['recurrence_rule'] === null ? null
            : $this->recurrenceRule(json_decode($target['recurrence_rule'], true, 512, JSON_THROW_ON_ERROR));
        if ($oldRule !== null && $oldRule['limit_type'] === 'count') {
            $oldRule['count'] = count($selected);
        }
        if (($oldRule['frequency'] ?? null) === 'weekly'
            && ($input['rule']['frequency'] ?? null) === 'weekly') {
            $originalStart = Recurrence::fromDatabase($target['starts_at'])
                ->setTimezone(new DateTimeZone('Europe/Berlin'));
            $oldWeekdays = $oldRule['weekdays'] ?: [
                ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'][(int) $originalStart->format('N') - 1],
            ];
            $oldRule['weekdays'] = $oldWeekdays;
            $oldParameters = $oldRule;
            $newParameters = $input['rule'];
            unset($oldParameters['weekdays'], $newParameters['weekdays']);
            if ($oldParameters === $newParameters) {
                $codes = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];
                $shiftDays = (int) $originalStart->setTime(0, 0)
                    ->diff($input['start']->setTime(0, 0))->format('%r%a');
                $shiftedDays = array_map(
                    static fn(string $day): string => $codes[(array_search($day, $codes, true) + $shiftDays % 7 + 7) % 7],
                    $oldWeekdays
                );
                sort($shiftedDays);
                $input['rule']['weekdays'] = $shiftedDays;
                $oldRule['weekdays'] = $shiftedDays;
            }
        }
        $ruleChanged = $oldRule !== $input['rule'];
        $shift = Recurrence::fromDatabase($target['starts_at'])
            ->setTimezone(new DateTimeZone('Europe/Berlin'))->diff($input['start']);
        $duration = $input['end']->getTimestamp() - $input['start']->getTimestamp();
        $schedule = [];
        foreach ($selected as $id) {
            $row = $this->occurrenceDetails($id, $forUpdate);
            if ($row === null || $row['status'] !== ($requestEdit ? 'pending' : 'confirmed')) {
                throw new RuntimeException('Ein Termin der Buchung wurde inzwischen geändert.');
            }
            $start = Recurrence::fromDatabase($row['starts_at'])
                ->setTimezone(new DateTimeZone('Europe/Berlin'))->add($shift);
            $end = $start->modify('+' . $duration . ' seconds');
            $schedule[] = ['start' => $start, 'end' => $end];
        }
        if ($schedule === []) {
            throw new RuntimeException('Für den Änderungsumfang wurden keine Termine gefunden.');
        }
        if ($ruleChanged) {
            $schedule = Recurrence::generate($schedule[0]['start'], $schedule[0]['end'], $input['rule']);
        }
        return [$schedule, $ruleChanged];
    }

    private function editOccurrenceData(
        int $occurrenceId, array $data, array $actor, bool $requestEdit, bool $approve,
        bool $preserveTextAndCabins = false
    ): array {
        $scope = (string) ($data['scope'] ?? 'one');
        if (!in_array($scope, ['one', 'future', 'all'], true)) {
            throw new RuntimeException('Änderungsumfang ungültig.');
        }
        $target = $this->occurrenceDetails($occurrenceId);
        if ($requestEdit) {
            $isStaff = in_array($actor['role'], ['admin', 'manager'], true);
            if ($target === null || $target['status'] !== 'pending'
                || (!$isStaff && ($actor['role'] !== 'trainer'
                    || (int) $target['requested_by'] !== (int) $actor['id']))) {
                throw new RuntimeException('Die offene Buchungsanfrage wurde nicht gefunden.');
            }
        } elseif (!in_array($actor['role'], ['admin', 'manager'], true)) {
            throw new RuntimeException('Für Änderungen fehlen die Rechte.');
        } elseif ($target === null || $target['status'] !== 'confirmed') {
            throw new RuntimeException('Der bestätigte Termin wurde nicht gefunden.');
        }

        if (!array_key_exists('opponent', $data)) {
            $data['opponent'] = $target['opponent'];
        }
        $data = $this->applyTeamSelection($data, $actor, $target);
        $input = $this->validateBookingInput($data, $actor, (string) $target['event_type']);
        if ($requestEdit && !$approve && $input['cabin_rows'] !== []) {
            throw new RuntimeException('Buchungsanfragen können keine Kabinen belegen.');
        }
        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }
        $approved = 0;
        $approvalGroupId = null;
        try {
            if ($input['resource_mode'] === 'pitch') {
                $input['resource_ids'] = $this->resolvePitchRows($input['pitch_rows']);
            }
            $cabinLabels = $this->resolveCabinRows($input['cabin_rows']);
            $input['cabin_ids'] = array_keys($cabinLabels);
            $groupId = (int) $target['group_id'];
            $this->pdo->prepare('SELECT id FROM booking_groups WHERE id = :id FOR UPDATE')
                ->execute(['id' => $groupId]);
            $originalGroupId = $groupId;
            $queuedRequestNotifications = $requestEdit ? $this->pendingRequestNotifications($groupId) : [];
            $target = $this->occurrenceDetails($occurrenceId, true);
            $expectedStatus = $requestEdit ? 'pending' : 'confirmed';
            if ($target === null || $target['status'] !== $expectedStatus
                || (int) $target['group_id'] !== $groupId
                || ($requestEdit && !in_array($actor['role'], ['admin', 'manager'], true)
                    && (int) $target['requested_by'] !== (int) $actor['id'])) {
                throw new RuntimeException('Die Buchung wurde inzwischen geändert. Bitte öffne sie erneut.');
            }
            $notificationBefore = (!$requestEdit || $approve)
                ? $this->requestNotificationDetails($occurrenceId)
                : null;
            $data = $this->applyTeamSelection($data, $actor, $target);
            $input['details']['team_name'] = $this->optionalText($data['team_name'] ?? null, 120);
            $input['details']['title'] = $this->requiredTitle(
                $data['title'] ?? null, $input['details']['team_name'] !== null, ($data['event_type'] ?? '') === 'bus'
            );
            $selected = $this->occurrencesForScope(
                $groupId,
                $occurrenceId,
                $scope,
                !$requestEdit,
                false,
                $requestEdit
            );
            $notificationBeforeOccurrences = [];
            if ($notificationBefore !== null) {
                foreach ($selected as $selectedId) {
                    $selectedDetails = $this->requestNotificationDetails($selectedId);
                    if ($selectedDetails !== null) {
                        $notificationBeforeOccurrences[$selectedId] = $selectedDetails;
                    }
                }
            }
            $existingText = [];
            $templateCabins = [];
            if ($preserveTextAndCabins) {
                foreach ($selected as $id) {
                    $existingText[$id] = $this->occurrenceDetails($id, true);
                }
                $cabinQuery = $this->pdo->prepare(
                    'SELECT cabin_id, label FROM booking_cabin_assignments WHERE occurrence_id = :id'
                );
                $cabinQuery->execute(['id' => $occurrenceId]);
                foreach ($cabinQuery->fetchAll() as $cabin) {
                    $templateCabins[(int) $cabin['cabin_id']] = $cabin['label'];
                }
            }
            $pendingResources = [];
            $seriesResources = [];
            if ($requestEdit && $scope !== 'one') {
                $resourceQuery = $this->pdo->prepare(
                    "SELECT resource_id FROM booking_resource_assignments
                     WHERE occurrence_id = :id AND status = 'pending'"
                );
                foreach ($selected as $id) {
                    $resourceQuery->execute(['id' => $id]);
                    $pendingResources[$id] = array_map('intval', $resourceQuery->fetchAll(PDO::FETCH_COLUMN));
                    $seriesResources = array_merge($seriesResources, $pendingResources[$id]);
                }
                $seriesResources = array_values(array_unique($seriesResources));
            }
            if ($requestEdit) {
                $nextOccurrence = $this->pdo->prepare(
                    'SELECT COALESCE(MAX(occurrence_no), -1) + 1 FROM booking_occurrences WHERE group_id = :id'
                );
                $nextOccurrence->execute(['id' => $groupId]);
                $nextOccurrenceNo = (int) $nextOccurrence->fetchColumn();
                $hasDecided = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM booking_resource_assignments
                     WHERE occurrence_id = :id AND status <> 'pending'"
                );
                $clone = $this->pdo->prepare(
                    "INSERT INTO booking_occurrences
                        (group_id, occurrence_no, event_type, title, team_name, opponent, game_start_time, private_notes, starts_at, ends_at, status, is_spielplus_import)
                     SELECT group_id, :occurrence_no, event_type, title, team_name, opponent, game_start_time, private_notes, starts_at, ends_at, 'pending', is_spielplus_import
                     FROM booking_occurrences WHERE id = :id"
                );
                $move = $this->pdo->prepare(
                    "UPDATE booking_resource_assignments SET occurrence_id = :new_id
                     WHERE occurrence_id = :old_id AND status = 'pending'"
                );
                foreach ($selected as $index => $id) {
                    $hasDecided->execute(['id' => $id]);
                    if ((int) $hasDecided->fetchColumn() === 0) {
                        continue;
                    }
                    $clone->execute(['occurrence_no' => $nextOccurrenceNo++, 'id' => $id]);
                    $newId = (int) $this->pdo->lastInsertId();
                    $move->execute(['new_id' => $newId, 'old_id' => $id]);
                    $this->refreshOccurrenceStatus($id);
                    $selected[$index] = $newId;
                    if (isset($pendingResources[$id])) {
                        $pendingResources[$newId] = $pendingResources[$id];
                    }
                    if ($id === $occurrenceId) {
                        $occurrenceId = $newId;
                    }
                }
            }
            $this->lockOccurrenceResources($selected, array_merge($input['resource_ids'], $input['cabin_ids']));
            $lockedResources = $this->loadActiveResources(array_merge($input['resource_ids'], $input['cabin_ids']), true);
            $this->ensureTrainerPitchChoices($lockedResources, $actor);
            [$schedule, $ruleChanged] = $this->editedSchedule($target, $selected, $input, $requestEdit, true);
            $splitPendingRequest = false;
            if ($requestEdit && $scope === 'all') {
                $confirmedCount = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM booking_occurrences
                     WHERE group_id = :group_id AND status <> 'pending'"
                );
                $confirmedCount->execute(['group_id' => $groupId]);
                $splitPendingRequest = (int) $confirmedCount->fetchColumn() > 0;
            }
            $splitConfirmedRequest = false;
            if ($preserveTextAndCabins && $scope === 'all') {
                $totalOccurrences = $this->pdo->prepare(
                    'SELECT COUNT(*) FROM booking_occurrences WHERE group_id = :group_id'
                );
                $totalOccurrences->execute(['group_id' => $groupId]);
                $splitConfirmedRequest = (int) $totalOccurrences->fetchColumn() !== count($selected);
            }
            if ($scope === 'future' || ($scope === 'one' && $ruleChanged)
                || ($splitPendingRequest && $ruleChanged) || $splitConfirmedRequest) {
                $groupId = $this->splitOccurrences($groupId, $selected, (int) $actor['id'], $input['rule']);
            } elseif ($scope === 'all' && !$splitPendingRequest) {
                $this->updateGroupRule($groupId, $input['rule']);
            }

            $update = $this->pdo->prepare(
                'UPDATE booking_occurrences
                 SET starts_at = :starts_at, ends_at = :ends_at,
                     event_type = :event_type, title = :title, team_name = :team_name, opponent = :opponent,
                     game_start_time = :game_start_time, private_notes = :private_notes
                 WHERE id = :id'
            );
            $insert = $this->pdo->prepare(
                "INSERT INTO booking_occurrences
                    (group_id, occurrence_no, event_type, title, team_name, opponent,
                     game_start_time, private_notes, starts_at, ends_at, status, is_spielplus_import)
                 VALUES (:group_id, :occurrence_no, :event_type, :title, :team_name, :opponent,
                        :game_start_time, :private_notes, :starts_at, :ends_at, :status, :is_spielplus_import)"
            );
            $maximum = $this->pdo->prepare(
                'SELECT COALESCE(MAX(occurrence_no), -1) FROM booking_occurrences WHERE group_id = :id'
            );
            $maximum->execute(['id' => $groupId]);
            $nextNumber = (int) $maximum->fetchColumn() + 1;
            $updated = [];
            foreach ($schedule as $index => $dates) {
                $values = $input['details'] + [
                    'starts_at' => Recurrence::toDatabase($dates['start']),
                    'ends_at' => Recurrence::toDatabase($dates['end']),
                ];
                if ($preserveTextAndCabins) {
                    $text = isset($selected[$index]) ? $existingText[$selected[$index]] : $target;
                    $values['title'] = $text['title'];
                    $values['private_notes'] = $text['private_notes'];
                }
                if (isset($selected[$index])) {
                    $id = $selected[$index];
                    $update->execute($values + ['id' => $id]);
                } else {
                    $insert->execute($values + [
                        'is_spielplus_import' => $target['is_spielplus_import'],
                        'group_id' => $groupId,
                        'occurrence_no' => $nextNumber++,
                        'status' => $expectedStatus,
                    ]);
                    $id = (int) $this->pdo->lastInsertId();
                }
                $resourcesForOccurrence = $input['resource_ids'];
                if (isset($pendingResources[$id])) {
                    $resourcesForOccurrence = array_values(array_unique(array_merge(
                        array_intersect($pendingResources[$id], $input['resource_ids']),
                        array_diff($input['resource_ids'], $seriesResources)
                    )));
                }
                if ($requestEdit && $resourcesForOccurrence === []) {
                    $remainingIds = $this->pdo->prepare(
                        'SELECT id FROM booking_resource_assignments WHERE occurrence_id = :id'
                    );
                    $remainingIds->execute(['id' => $id]);
                    $this->deleteOverrideReferences(array_map('intval', $remainingIds->fetchAll(PDO::FETCH_COLUMN)));
                    $this->pdo->prepare('DELETE FROM booking_occurrences WHERE id = :id')->execute(['id' => $id]);
                    continue;
                }
                $this->replaceResourceAssignments($id, $resourcesForOccurrence, $expectedStatus, $requestEdit);
                if (!$preserveTextAndCabins) {
                    $this->replaceCabinAssignments($id, $requestEdit && !$approve ? [] : $cabinLabels);
                } elseif (!isset($selected[$index])) {
                    $this->replaceCabinAssignments($id, $templateCabins);
                }
                if ($requestEdit) {
                    $this->refreshOccurrenceStatus($id);
                }
                $updated[$id] = $values;
            }
            foreach (array_slice($selected, count($schedule)) as $id) {
                $remainingIds = $this->pdo->prepare(
                    'SELECT id FROM booking_resource_assignments WHERE occurrence_id = :id'
                );
                $remainingIds->execute(['id' => $id]);
                $this->deleteOverrideReferences(array_map('intval', $remainingIds->fetchAll(PDO::FETCH_COLUMN)));
                $this->pdo->prepare('DELETE FROM booking_occurrences WHERE id = :id')->execute(['id' => $id]);
            }
            if ($requestEdit && $approve) {
                $pending = $this->pdo->prepare(
                    "SELECT id FROM booking_resource_assignments
                     WHERE occurrence_id = :id AND status = 'pending' FOR UPDATE"
                );
                $pendingIds = [];
                foreach (array_keys($updated) as $updatedId) {
                    $pending->execute(['id' => $updatedId]);
                    $pendingIds = array_merge($pendingIds, array_map('intval', $pending->fetchAll(PDO::FETCH_COLUMN)));
                }
                if ($pendingIds === []) {
                    throw new RuntimeException('Die Anfrage enthält keine offenen Plätze mehr.');
                }
                foreach ($pendingIds as $id) {
                    $this->setAssignmentStatus($id, 'confirmed');
                }
                foreach (array_keys($updated) as $updatedId) {
                    $this->refreshOccurrenceStatus($updatedId);
                }
                $occurrenceId = (int) array_key_first($updated);
                $approvalGroupId = (int) $this->occurrenceDetails($occurrenceId)['group_id'];
                $approved = count($pendingIds);
            }
            if ($ownTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $exception) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        $mailErrors = [];
        $notificationDelivery = null;
        $requestDetails = null;
        if ($requestEdit) {
            $mailErrors = $this->refreshPendingRequestNotifications(
                [$originalGroupId, $groupId], $queuedRequestNotifications
            );
            if ($queuedRequestNotifications === [] && !$approve && $updated !== [] && $actor['role'] === 'trainer') {
                $mailErrors = $this->notifyApprovers('updated', $occurrenceId);
            } elseif ($queuedRequestNotifications !== [] && !$approve && $updated !== [] && $actor['role'] === 'trainer') {
                $mailErrors = array_merge($mailErrors, $this->notifyApprovers('updated', $occurrenceId, null, null, false, [], true, false));
            }
        }
        if ($approvalGroupId !== null) {
            $requestDetails = $this->requestNotificationDetails($occurrenceId);
        }
        if ($notificationBefore !== null && $updated !== []) {
            $changes = [];
            $impactTimes = [];
            $nowUtc = gmdate('Y-m-d H:i:s');
            foreach ($notificationBeforeOccurrences as $id => $before) {
                $after = isset($updated[$id]) ? $this->requestNotificationDetails((int) $id) : null;
                if ($after !== null && !$this->notificationDetailsChanged($before, $after)) {
                    continue;
                }
                $impact = (string) (($after ?? $before)['starts_at'] ?? '');
                if ($impact <= $nowUtc) {
                    continue;
                }
                $changes[] = ['before' => $before, 'after' => $after];
                $impactTimes[] = $impact;
            }
            foreach (array_keys($updated) as $id) {
                if (isset($notificationBeforeOccurrences[$id])) {
                    continue;
                }
                $after = $this->requestNotificationDetails((int) $id);
                if ($after !== null && (string) $after['starts_at'] > $nowUtc) {
                    $changes[] = ['before' => null, 'after' => $after];
                    $impactTimes[] = (string) $after['starts_at'];
                }
            }
            if ($changes !== []) {
                $changeSummary = $this->bookingChangeSummary($changes);
                $notificationAfter = $changes[0]['after'] ?? $changes[0]['before'];
                $notificationAfter = $this->notificationSeriesDetails($notificationAfter, count($changes));
                $notificationAfter['previous_team_name'] = $changes[0]['before']['team_name'] ?? $notificationAfter['team_name'];
                $notificationDelivery = [
                    'details' => $notificationAfter,
                    'heading' => 'Buchung geändert',
                    'body' => $this->bookingNoticeBody(
                        $notificationAfter,
                        'Die Buchung wurde geändert. Geändert haben sich (alt → neu):',
                        false,
                        [['Änderungen', $changeSummary]]
                    ),
                    'requester_body' => $changeSummary,
                    'impact_at' => min(array_filter(
                        $impactTimes,
                        static fn(string $start): bool => $start !== ''
                    )),
                    'target_occurrence_id' => isset($notificationAfter['id'])
                        ? (int) $notificationAfter['id'] : null,
                ];
                if ($ownTransaction) {
                    $mailErrors = array_merge($mailErrors, $this->notifyTeamTrainers(
                        $notificationDelivery['details'],
                        $notificationDelivery['heading'],
                        $notificationDelivery['body'],
                        $notificationDelivery['impact_at'],
                        $notificationDelivery['target_occurrence_id'],
                        $approvalGroupId !== null ? (int) ($notificationBefore['requester_id'] ?? 0) : 0
                    ));
                }
            }
        }
        $spielplusCreate = ($data['spielplus_create'] ?? '') === '1';
        if (in_array($actor['role'], ['admin', 'manager'], true) && (!$requestEdit || $approve)) {
            foreach ($updated as $id => $values) {
                $before = $notificationBeforeOccurrences[$id] ?? null;
                $occurrenceId = (int) $id;
                $beforeIsMatch = $before !== null
                    && ($before['event_type'] ?? '') === 'match'
                    && trim((string) ($before['opponent'] ?? '')) !== '';
                $isMatch = ($values['event_type'] ?? '') === 'match'
                    && trim((string) ($values['opponent'] ?? '')) !== '';
                $relevantChanged = $before === null
                    || ($before['event_type'] ?? '') !== ($values['event_type'] ?? '')
                    || trim((string) ($before['team_name'] ?? '')) !== trim((string) ($values['team_name'] ?? ''))
                    || trim((string) ($before['opponent'] ?? '')) !== trim((string) ($values['opponent'] ?? ''))
                    || substr((string) ($before['game_start_time'] ?? ''), 0, 5)
                        !== substr((string) ($values['game_start_time'] ?? ''), 0, 5);
                if ($requestEdit && $approve || $relevantChanged) {
                    try {
                        if ($spielplusCreate && $isMatch) {
                            if ($requestEdit && $approve) {
                                $this->spielplusNotifications->enqueueCreation(
                                    $values,
                                    ($data['official_referee'] ?? '') === '1',
                                    $occurrenceId
                                );
                            } else {
                                $this->spielplusNotifications->enqueueUpdate(
                                    $values,
                                    ($data['official_referee'] ?? '') === '1',
                                    $occurrenceId
                                );
                            }
                        } elseif ($beforeIsMatch || $isMatch) {
                            $this->spielplusNotifications->discardPending($occurrenceId);
                        }
                    } catch (Throwable $exception) {
                        $mailErrors[] = 'SpielPlus-Mail konnte nicht vorgemerkt werden: ' . $exception->getMessage();
                    }
                } elseif (!$requestEdit && $isMatch) {
                    try {
                        $this->spielplusNotifications->refreshPending($values, $occurrenceId);
                    } catch (Throwable $exception) {
                        $mailErrors[] = 'SpielPlus-Mail konnte nicht aktualisiert werden: ' . $exception->getMessage();
                    }
                }
            }
        }
        if ($requestDetails !== null) {
            $mailErrors = array_merge(
                $mailErrors,
                $notificationDelivery === null
                    ? $this->notifyRequesterOfRequest($requestDetails, 'freigegeben')
                    : $this->notifyRequesterOfApprovedChange($requestDetails, $notificationDelivery)
            );
        }

        return [
            'updated' => count($updated),
            'approved' => $approved,
            'mail_errors' => $mailErrors,
            'notification_delivery' => $notificationDelivery,
        ];
    }

    private function validateBookingInput(array $data, array $actor, ?string $allowArchivedType = null): array
    {
        $eventType = (string) ($data['event_type'] ?? '');
        $isBus = $eventType === 'bus';
        $resourceMode = $isBus ? 'bus' : (string) ($data['resource_mode'] ?? '');
        if (!$isBus && !$this->bookingTypes->isActive($eventType) && $eventType !== $allowArchivedType) {
            throw new RuntimeException('Terminart ungültig.');
        }
        if (!$isBus && $resourceMode !== 'pitch') {
            throw new RuntimeException('Kabinen können nur zusammen mit einem Platz gebucht werden.');
        }
        if (!$isBus && $actor['role'] === 'trainer' && !$this->bookingTypes->isTrainerRequestable($eventType)) {
            throw new RuntimeException('Trainer dürfen für diese Buchungsart keine Anfragen stellen.');
        }
        $resourceInput = $data['resource_ids'] ?? [];
        if (!is_array($resourceInput)) {
            throw new RuntimeException('Bitte wähle die zu buchenden Ressourcen aus.');
        }
        $pitchRows = $resourceMode === 'pitch' ? $this->validatePitchRows($data, $resourceInput, $actor) : [];
        $resourceIds = $resourceMode === 'pitch'
            ? array_values(array_filter(array_column($pitchRows, 'id'), static fn($id): bool => $id !== null))
            : $this->normalizeIds($resourceInput);
        if (($resourceMode === 'pitch' && $pitchRows === []) || ($isBus && $resourceIds === [])) {
            throw new RuntimeException($isBus ? 'Wähle ein Fahrzeug aus.' : 'Wähle mindestens einen Platz aus.');
        }
        if ($isBus && count($resourceIds) !== 1) {
            throw new RuntimeException('Eine Busbuchung kann genau einen Bus enthalten.');
        }
        $cabinInput = $data['cabin_ids'] ?? [];
        if (!is_array($cabinInput)) {
            throw new RuntimeException('Die Kabinenauswahl ist ungültig.');
        }
        $cabinRows = $this->validateCabinRows($data, $cabinInput, $resourceMode === 'pitch');
        if ($actor['role'] === 'trainer' && $cabinRows !== []) {
            throw new RuntimeException('Buchungsanfragen können keine Kabinen belegen.');
        }
        if ($resourceIds !== []) {
            $selectedResources = $this->loadActiveResources($resourceIds);
            $types = array_values(array_unique(array_column($selectedResources, 'type')));
            if ($types !== [$resourceMode]) {
                throw new RuntimeException('Die ausgewählten Ressourcen passen nicht zur Buchungsart.');
            }
            $this->ensureTrainerPitchChoices($selectedResources, $actor);
        }
        $start = Recurrence::parseLocalDateTime((string) ($data['starts_at'] ?? ''));
        $end = Recurrence::parseLocalDateTime((string) ($data['ends_at'] ?? ''));
        if ($end <= $start) {
            throw new RuntimeException('Das Ende muss nach dem Beginn liegen.');
        }
        return [
            'resource_mode' => $resourceMode,
            'resource_ids' => $resourceIds,
            'pitch_rows' => $pitchRows,
            'cabin_ids' => array_column($cabinRows, 'id'),
            'cabin_rows' => $cabinRows,
            'start' => $start,
            'end' => $end,
            'rule' => $this->recurrenceRule($data, $isBus, $start),
            'details' => $this->validateEventDetails($data, $eventType, $start, $end),
        ];
    }

    private function recurrenceRule(array $data, bool $isBus = false, ?\DateTimeImmutable $start = null): ?array
    {
        $frequency = (string) ($data['frequency'] ?? 'none');
        if ($frequency === 'none') {
            return null;
        }
        if ($isBus) {
            throw new RuntimeException('Busbuchungen können nicht als Serie angelegt werden.');
        }
        if (!is_array($data['weekdays'] ?? [])) {
            throw new RuntimeException('Die Wochentage der Wiederholung sind ungültig.');
        }
        $weekdays = $frequency === 'weekly'
            ? ($start === null
                ? array_values(array_unique(array_map('strtoupper', $data['weekdays'] ?? [])))
                : [['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'][(int) $start->format('N') - 1]])
            : [];
        sort($weekdays);
        $limit = (string) ($data['limit_type'] ?? '');

        return [
            'frequency' => $frequency,
            'interval' => (int) ($data['interval'] ?? 1),
            'weekdays' => $weekdays,
            'limit_type' => $limit,
            'count' => $limit === 'count' ? (int) ($data['count'] ?? 0) : null,
            'until' => $limit === 'until' ? (string) ($data['until'] ?? '') : null,
        ];
    }

    private function validateEventDetails(
        array $data,
        string $eventType,
        DateTimeImmutable $start,
        DateTimeImmutable $end
    ): array
    {
        foreach (['title', 'team_name', 'opponent'] as $field) {
            if (isset($data[$field]) && !is_string($data[$field])) {
                throw new RuntimeException('Die Textangaben sind ungültig.');
            }
        }
        $teamName = $this->optionalText($data['team_name'] ?? null, 120);
        $title = $this->requiredTitle($data['title'] ?? null, $teamName !== null, $eventType === 'bus');
        $opponent = $eventType === 'match' ? $this->optionalText($data['opponent'] ?? null, 120) : null;
        if ($opponent !== null && preg_match('/[^\s\p{Z}]/u', $opponent) !== 1) {
            $opponent = null;
        }
        $gameStartTime = null;
        if ($eventType === 'match') {
            $gameStartTime = (string) ($data['game_start_time'] ?? '');
            if (preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $gameStartTime) !== 1) {
                throw new RuntimeException('Bitte gib einen gültigen Anstoß an.');
            }
            [$hour, $minute] = array_map('intval', explode(':', $gameStartTime));
            $gameStart = $start->setTime($hour, $minute);
            if ($gameStart < $start) {
                $gameStart = $gameStart->modify('+1 day');
            }
            if ($gameStart < $start || $gameStart >= $end) {
                throw new RuntimeException('Der Anstoß muss innerhalb des gebuchten Zeitraums liegen.');
            }
            $gameStartTime .= ':00';
        }

        return [
            'event_type' => $eventType,
            'title' => $title,
            'opponent' => $opponent,
            'game_start_time' => $gameStartTime,
            'team_name' => $teamName,
            'private_notes' => $this->optionalText($data['private_notes'] ?? null, 4000),
        ];
    }

    private function validateCabins(array $input, bool $allow): array
    {
        if (!is_array($input)) {
            throw new RuntimeException('Die Kabinenauswahl ist ungültig.');
        }

        $ids = $this->normalizeIds($input);
        if ($ids === []) {
            return [];
        }
        if (!$allow) {
            throw new RuntimeException('Kabinen können nur einer Platzbuchung zugeordnet werden.');
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->pdo->prepare(
            "SELECT r.id
             FROM resources r
             JOIN resource_categories rc ON rc.id = r.category_id
             WHERE rc.code = 'cabin' AND r.is_active = 1 AND r.id IN ({$placeholders})"
        );
        $statement->execute($ids);
        $validIds = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
        if (count($validIds) !== count($ids)) {
            throw new RuntimeException('Eine ausgewählte Kabine ist ungültig oder deaktiviert.');
        }

        return $validIds;
    }

    private function validateCabinRows(array $data, array $legacyIds, bool $allow): array
    {
        $rows = $data['cabin_rows'] ?? (isset($data['cabin_rows_present']) ? [] : null);
        if ($rows === null) {
            return array_map(static fn(int $id): array => ['id' => $id, 'name' => null, 'label' => null],
                $this->validateCabins($legacyIds, $allow));
        }
        if (!is_array($rows) || !$allow && $rows !== []) {
            throw new RuntimeException('Die Kabinenauswahl ist ungültig.');
        }
        $result = [];
        $ids = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null)
                || !is_string($row['name'] ?? '') || !is_string($row['label'] ?? '')) {
                throw new RuntimeException('Die Kabinenauswahl ist ungültig.');
            }
            $id = $row['id'];
            $name = trim($row['name'] ?? '');
            $label = $this->optionalText($row['label'] ?? '', 500);
            if ($id === 'custom') {
                if ($name === '' || mb_strlen($name) > 120 || preg_match('/[^\s\p{Z}]/u', $name) !== 1) {
                    throw new RuntimeException('Ein Kabinenname muss zwischen 1 und 120 Zeichen lang sein.');
                }
                $result[] = ['id' => null, 'name' => $name, 'label' => $label];
            } else {
                $validId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($validId === false) {
                    throw new RuntimeException('Bitte wähle für jede Zeile eine Kabine aus.');
                }
                $ids[] = $validId;
                $result[] = ['id' => $validId, 'name' => null, 'label' => $label];
            }
        }
        if (count($ids) !== count(array_unique($ids))) {
            throw new RuntimeException('Eine Kabine darf pro Buchung nur einmal ausgewählt werden.');
        }
        $this->validateCabins($ids, $allow);
        return $result;
    }

    private function resolveCabinRows(array $rows): array
    {
        return $this->resolveBookingRows($rows, 'cabin');
    }

    private function resolveBookingRows(array $rows, string $type): array
    {
        $resolved = [];
        $isCabin = $type === 'cabin';
        $customRows = array_filter($rows, static fn(array $row): bool => $row['id'] === null);
        if ($customRows !== []) {
            $category = $this->pdo->prepare('SELECT id FROM resource_categories WHERE code = ? FOR UPDATE');
            $category->execute([$type]);
            $categoryId = $category->fetchColumn();
            if ($categoryId === false) {
                throw new RuntimeException($isCabin ? 'Die Kabinenkategorie wurde nicht gefunden.' : 'Die Platzkategorie wurde nicht gefunden.');
            }
            $find = $this->pdo->prepare('SELECT id, is_active FROM resources WHERE category_id = ? AND name = ?');
            $flag = $isCabin ? 'is_booking_cabin' : 'is_booking_pitch';
            $insert = $this->pdo->prepare(
                "INSERT INTO resources (category_id, name, {$flag}) VALUES (?, ?, 1)"
            );
        }
        foreach ($rows as $row) {
            $id = $row['id'];
            if ($id === null) {
                $find->execute([$categoryId, $row['name']]);
                $resource = $find->fetch();
                if ($resource === false) {
                    $insert->execute([$categoryId, $row['name']]);
                    $id = (int) $this->pdo->lastInsertId();
                } elseif (!(bool) $resource['is_active']) {
                    throw new RuntimeException($isCabin
                        ? 'Eine Kabine mit diesem Namen ist deaktiviert.'
                        : 'Ein Platz mit diesem Namen ist deaktiviert.');
                } else {
                    $id = (int) $resource['id'];
                }
            }
            if (array_key_exists($id, $resolved)) {
                throw new RuntimeException($isCabin
                    ? 'Eine Kabine darf pro Buchung nur einmal ausgewählt werden.'
                    : 'Ein Platz darf pro Buchung nur einmal ausgewählt werden.');
            }
            $resolved[$id] = $row['label'] ?? null;
        }
        return $resolved;
    }

    private function validatePitchRows(array $data, array $legacyIds, array $actor): array
    {
        $rows = $data['pitch_rows'] ?? (isset($data['pitch_rows_present']) ? [] : null);
        if ($rows === null) {
            return array_map(static fn(int $id): array => ['id' => $id, 'name' => null],
                $this->normalizeIds($legacyIds));
        }
        if (!is_array($rows)) {
            throw new RuntimeException('Die Platzauswahl ist ungültig.');
        }
        $result = [];
        $ids = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || !is_string($row['name'] ?? '')) {
                throw new RuntimeException('Die Platzauswahl ist ungültig.');
            }
            if ($row['id'] === 'custom') {
                $name = trim($row['name'] ?? '');
                if ($actor['role'] === 'trainer') {
                    throw new RuntimeException('Trainer können nur vorhandene Plätze auswählen.');
                }
                if ($name === '' || mb_strlen($name) > 120 || preg_match('/[^\s\p{Z}]/u', $name) !== 1) {
                    throw new RuntimeException('Ein Platzname muss zwischen 1 und 120 Zeichen lang sein.');
                }
                $result[] = ['id' => null, 'name' => $name];
            } else {
                $id = filter_var($row['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false) {
                    throw new RuntimeException('Bitte wähle für jede Zeile einen Platz aus.');
                }
                $ids[] = $id;
                $result[] = ['id' => $id, 'name' => null];
            }
        }
        if (count($ids) !== count(array_unique($ids))) {
            throw new RuntimeException('Ein Platz darf pro Buchung nur einmal ausgewählt werden.');
        }
        return $result;
    }

    private function resolvePitchRows(array $rows): array
    {
        return array_keys($this->resolveBookingRows($rows, 'pitch'));
    }

    private function ensureTrainerPitchChoices(array $resources, array $actor): void
    {
        if ($actor['role'] !== 'trainer') {
            return;
        }
        foreach ($resources as $resource) {
            if ($resource['type'] === 'pitch' && (bool) $resource['is_booking_pitch']) {
                throw new RuntimeException('Trainer können nur vorhandene Plätze auswählen.');
            }
        }
    }

    private function loadActiveResources(array $ids, bool $forUpdate = false): array
    {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->pdo->prepare(
            "SELECT r.id, rc.code AS type, r.name, r.is_booking_pitch
             FROM resources r
             JOIN resource_categories rc ON rc.id = r.category_id
             WHERE r.is_active = 1 AND r.id IN ({$placeholders})"
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute($ids);
        $resources = $statement->fetchAll();
        if (count($resources) !== count($ids)) {
            throw new RuntimeException('Eine oder mehrere Ressourcen sind ungültig oder deaktiviert.');
        }

        return $resources;
    }

    private function lockResources(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return;
        }

        sort($ids);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->pdo->prepare(
            "SELECT id FROM resources WHERE id IN ({$placeholders}) ORDER BY id FOR UPDATE"
        );
        $statement->execute($ids);
        $statement->fetchAll();
    }

    private function lockOccurrenceResources(array $occurrenceIds, array $additionalResourceIds = []): void
    {
        if ($occurrenceIds === []) {
            $this->lockResources($additionalResourceIds);
            return;
        }

        $placeholders = implode(',', array_fill(0, count($occurrenceIds), '?'));
        $statement = $this->pdo->prepare(
            "SELECT a.resource_id, bca.cabin_id
             FROM booking_resource_assignments a
             LEFT JOIN booking_cabin_assignments bca ON bca.occurrence_id = a.occurrence_id
             WHERE a.occurrence_id IN ({$placeholders})"
        );
        $statement->execute($occurrenceIds);
        $ids = [];
        foreach ($statement->fetchAll() as $row) {
            $ids[] = (int) $row['resource_id'];
            if ($row['cabin_id'] !== null) {
                $ids[] = (int) $row['cabin_id'];
            }
        }
        $this->lockResources(array_merge($ids, $additionalResourceIds));
    }

    private function replaceResourceAssignments(
        int $occurrenceId, array $resourceIds, string $status = 'confirmed', bool $pendingRequest = false
    ): void
    {
        $existing = $this->pdo->prepare(
            'SELECT id, resource_id, status FROM booking_resource_assignments WHERE occurrence_id = :id FOR UPDATE'
        );
        $existing->execute(['id' => $occurrenceId]);
        $remaining = array_fill_keys($resourceIds, true);
        foreach ($existing->fetchAll() as $assignment) {
            $resourceId = (int) $assignment['resource_id'];
            if ($pendingRequest) {
                if ($assignment['status'] === 'confirmed') {
                    if (isset($remaining[$resourceId])) {
                        throw new RuntimeException('Ein bereits freigegebener Platz kann nicht erneut angefragt werden.');
                    }
                    continue;
                }
                if ($assignment['status'] === 'pending') {
                    if (isset($remaining[$resourceId])) {
                        unset($remaining[$resourceId]);
                    } else {
                        $this->pdo->prepare('DELETE FROM booking_resource_assignments WHERE id = :id')
                            ->execute(['id' => $assignment['id']]);
                    }
                    continue;
                }
                if (isset($remaining[$resourceId]) && in_array($assignment['status'], ['rejected', 'withdrawn'], true)) {
                    $this->setAssignmentStatus((int) $assignment['id'], $status);
                    unset($remaining[$resourceId]);
                } elseif (isset($remaining[$resourceId])) {
                    throw new RuntimeException('Ein bereits abgeschlossener Platz kann nicht erneut angefragt werden.');
                }
                continue;
            }
            if (isset($remaining[$resourceId])) {
                $this->setAssignmentStatus((int) $assignment['id'], $status);
                unset($remaining[$resourceId]);
            } elseif ($assignment['status'] === 'confirmed') {
                $this->deleteOverrideReferences([(int) $assignment['id']]);
                $this->pdo->prepare('DELETE FROM booking_resource_assignments WHERE id = :id')
                    ->execute(['id' => $assignment['id']]);
            }
        }
        $insert = $this->pdo->prepare(
            "INSERT INTO booking_resource_assignments (occurrence_id, resource_id, status)
             VALUES (:occurrence_id, :resource_id, :status)"
        );
        foreach (array_keys($remaining) as $resourceId) {
            $insert->execute([
                'occurrence_id' => $occurrenceId,
                'resource_id' => $resourceId,
                'status' => $status,
            ]);
        }
    }

    private function replaceCabinAssignments(int $occurrenceId, array $cabinLabels): void
    {
        $this->pdo->prepare(
            'DELETE FROM booking_cabin_assignments WHERE occurrence_id = :occurrence_id'
        )->execute(['occurrence_id' => $occurrenceId]);
        $insert = $this->pdo->prepare(
            'INSERT INTO booking_cabin_assignments (occurrence_id, cabin_id, label)
             VALUES (:occurrence_id, :cabin_id, :label)'
        );
        foreach ($cabinLabels as $cabinId => $label) {
            $insert->execute(['occurrence_id' => $occurrenceId, 'cabin_id' => $cabinId, 'label' => $label]);
        }
    }

    private function loadAssignmentsForUpdate(array $ids): array
    {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->pdo->prepare(
            "SELECT a.id, a.resource_id, a.status, rc.code AS resource_type, o.id AS occurrence_id, o.group_id,
                    o.starts_at, o.ends_at, o.event_type, o.title,
                    (SELECT GROUP_CONCAT(cabin_id)
                     FROM booking_cabin_assignments WHERE occurrence_id = a.occurrence_id) AS cabin_ids_raw
             FROM booking_resource_assignments a
             JOIN booking_occurrences o ON o.id = a.occurrence_id
             JOIN resources r ON r.id = a.resource_id
             JOIN resource_categories rc ON rc.id = r.category_id
             WHERE a.id IN ({$placeholders})
             FOR UPDATE"
        );
        $statement->execute($ids);
        $rows = $statement->fetchAll();
        foreach ($rows as &$row) {
            $row['cabin_ids'] = $row['cabin_ids_raw'] === null
                ? []
                : array_map('intval', explode(',', $row['cabin_ids_raw']));
        }
        unset($row);

        return $rows;
    }

    private function setAssignmentStatus(int $id, string $status): void
    {
        $this->pdo->prepare(
            'UPDATE booking_resource_assignments SET status = :status WHERE id = :id'
        )->execute(['status' => $status, 'id' => $id]);
    }

    private function refreshOccurrenceStatus(int $occurrenceId): void
    {
        $statement = $this->pdo->prepare(
            'SELECT status FROM booking_resource_assignments WHERE occurrence_id = :id'
        );
        $statement->execute(['id' => $occurrenceId]);
        $statuses = $statement->fetchAll(PDO::FETCH_COLUMN);
        $status = 'rejected';
        if (in_array('pending', $statuses, true)) {
            $status = 'pending';
        } elseif (in_array('confirmed', $statuses, true)) {
            $status = 'confirmed';
        } elseif (in_array('withdrawn', $statuses, true)) {
            $status = 'withdrawn';
        }

        $this->pdo->prepare('UPDATE booking_occurrences SET status = :status WHERE id = :id')
            ->execute(['status' => $status, 'id' => $occurrenceId]);
    }

    private function assignmentDetails(int $assignmentId, bool $forUpdate = false): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT a.id, a.status, a.resource_id, rc.code AS resource_type, o.id AS occurrence_id,
                    o.occurrence_no,
                    o.group_id, o.event_type, o.title, o.team_name, g.requested_by, o.starts_at, o.ends_at,
                    u.email AS requester_email,
                    u.name AS requester_name
             FROM booking_resource_assignments a
             JOIN booking_occurrences o ON o.id = a.occurrence_id
             JOIN booking_groups g ON g.id = o.group_id
             JOIN resources r ON r.id = a.resource_id
             JOIN resource_categories rc ON rc.id = r.category_id
             LEFT JOIN users u ON u.id = g.requested_by AND u.status = \'active\'
             WHERE a.id = :id' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute(['id' => $assignmentId]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    private function occurrenceDetails(int $occurrenceId, bool $forUpdate = false): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT o.id, o.group_id, o.occurrence_no, o.event_type, o.title, o.team_name, o.opponent, o.game_start_time,
                    o.private_notes, o.starts_at, o.ends_at,
                    o.status, o.rejection_reason, o.created_at, o.updated_at, o.is_spielplus_import,
                    g.recurrence_rule, g.requested_by,
                    u.email AS requester_email,
                    u.name AS requester_name
             FROM booking_occurrences o
             JOIN booking_groups g ON g.id = o.group_id
             LEFT JOIN users u ON u.id = g.requested_by AND u.status = \'active\'
             WHERE o.id = :id'
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute(['id' => $occurrenceId]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    private function occurrencesForScope(
        int $groupId,
        int $occurrenceId,
        string $scope,
        bool $confirmedOnly = false,
        bool $activeOnly = false,
        bool $pendingOnly = false
    ): array
    {
        if ($scope === 'one') {
            return [$occurrenceId];
        }

        $target = $this->occurrenceDetails($occurrenceId);
        $sql = 'SELECT id FROM booking_occurrences WHERE group_id = :group_id';
        if ($confirmedOnly) {
            $sql .= " AND status = 'confirmed'";
        } elseif ($pendingOnly) {
            $sql .= " AND status = 'pending'";
        } elseif ($activeOnly) {
            $sql .= " AND status IN ('confirmed', 'pending')";
        }
        if ($scope === 'future') {
            $sql .= ' AND occurrence_no >= :occurrence_no';
        }
        $sql .= ' ORDER BY occurrence_no';
        $statement = $this->pdo->prepare($sql);
        $parameters = ['group_id' => $groupId];
        if ($scope === 'future') {
            $parameters['occurrence_no'] = $target['occurrence_no'];
        }
        $statement->execute($parameters);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private function splitOccurrences(int $groupId, array $selected, int $actorId, ?array $rule): int
    {
        $insert = $this->pdo->prepare(
            'INSERT INTO booking_groups (created_by, requested_by, recurrence_rule, recurrence_until)
             SELECT :created_by, requested_by, :recurrence_rule, recurrence_until
             FROM booking_groups WHERE id = :group_id'
        );
        $insert->execute([
            'created_by' => $actorId,
            'recurrence_rule' => $rule === null ? null : json_encode($rule, JSON_THROW_ON_ERROR),
            'group_id' => $groupId,
        ]);
        $newGroupId = (int) $this->pdo->lastInsertId();

        $update = $this->pdo->prepare(
            'UPDATE booking_occurrences SET group_id = :new_group_id, occurrence_no = :occurrence_no
             WHERE id = :id'
        );
        foreach ($selected as $index => $id) {
            $update->execute([
                'new_group_id' => $newGroupId,
                'occurrence_no' => $index,
                'id' => $id,
            ]);
        }
        $this->updateGroupRule($newGroupId, $rule);
        $old = $this->pdo->prepare(
            "SELECT g.recurrence_rule, COUNT(o.id) AS remaining, MAX(o.starts_at) AS last_start
             FROM booking_groups g LEFT JOIN booking_occurrences o
               ON o.group_id = g.id AND o.status IN ('confirmed', 'pending')
             WHERE g.id = :id GROUP BY g.id"
        );
        $old->execute(['id' => $groupId]);
        $row = $old->fetch();
        if ($row !== false && $row['recurrence_rule'] !== null && (int) $row['remaining'] > 0) {
            $oldRule = json_decode($row['recurrence_rule'], true, 512, JSON_THROW_ON_ERROR);
            if ($oldRule['limit_type'] === 'count') {
                $oldRule['count'] = (int) $row['remaining'];
            } else {
                $oldRule['until'] = Recurrence::fromDatabase($row['last_start'])
                    ->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
            }
            $this->updateGroupRule($groupId, $oldRule);
        }
        $remaining = $this->pdo->prepare('SELECT COUNT(*) FROM booking_occurrences WHERE group_id = :id');
        $remaining->execute(['id' => $groupId]);
        if ((int) $remaining->fetchColumn() === 0) {
            $this->pdo->prepare('DELETE FROM booking_groups WHERE id = :id')->execute(['id' => $groupId]);
        }

        return $newGroupId;
    }

    private function updateGroupRule(int $groupId, ?array $rule): void
    {
        $this->pdo->prepare(
            'UPDATE booking_groups SET recurrence_rule = :rule, recurrence_until = :until WHERE id = :id'
        )->execute([
            'id' => $groupId,
            'rule' => $rule === null ? null : json_encode($rule, JSON_THROW_ON_ERROR),
            'until' => $rule !== null && $rule['limit_type'] === 'until' ? $rule['until'] : null,
        ]);
    }

    private function requestNotificationDetails(int $occurrenceId, bool $pendingOnly = false): ?array
    {
        $statement = $this->pdo->prepare(
            "SELECT o.id, o.event_type, o.title, o.team_name, o.opponent, o.game_start_time,
                    o.private_notes, o.starts_at, o.ends_at,
                    COALESCE(bt.name, CASE WHEN o.event_type = 'bus' THEN 'Fahrzeugbuchung' ELSE 'Buchung' END) AS type_name,
                    g.recurrence_rule,
                    requester.name AS requester_name,
                    requester.id AS requester_id,
                    requester.email AS requester_email,
                    requester.status AS requester_status,
                    GROUP_CONCAT(DISTINCT r.name ORDER BY r.name SEPARATOR ', ') AS resource_names,
                    (SELECT GROUP_CONCAT(DISTINCT cabin.name ORDER BY cabin.name SEPARATOR ', ')
                     FROM booking_cabin_assignments bca JOIN resources cabin ON cabin.id = bca.cabin_id
                     WHERE bca.occurrence_id = o.id) AS cabin_names
             FROM booking_occurrences o
             JOIN booking_groups g ON g.id = o.group_id
             LEFT JOIN booking_types bt ON bt.code = o.event_type
             LEFT JOIN users requester ON requester.id = g.requested_by
             LEFT JOIN booking_resource_assignments a ON a.occurrence_id = o.id"
                . ($pendingOnly ? " AND a.status = 'pending'" : '') . "
             LEFT JOIN resources r ON r.id = a.resource_id
             WHERE o.id = :id
             GROUP BY o.id, o.event_type, o.title, o.team_name, o.opponent, o.game_start_time, o.private_notes,
                      o.starts_at, o.ends_at, bt.name, g.recurrence_rule, requester.id, requester.name,
                      requester.email, requester.status"
        );
        $statement->execute(['id' => $occurrenceId]);

        $details = $statement->fetch();
        return $details === false ? null : $details;
    }

    private function notificationSeriesDetails(array $details, int $count): array
    {
        $details['affected_count'] = $count;
        if ($count === 1) {
            $details['recurrence_rule'] = null;
        } elseif (!empty($details['recurrence_rule'])) {
            $rule = json_decode($details['recurrence_rule'], true, 512, JSON_THROW_ON_ERROR);
            if (($rule['limit_type'] ?? '') === 'count') {
                $rule['count'] = $count;
                $details['recurrence_rule'] = json_encode($rule, JSON_THROW_ON_ERROR);
            }
        }
        return $details;
    }

    private function futureNotificationDetails(array $occurrences): ?array
    {
        $now = gmdate('Y-m-d H:i:s');
        $future = array_values(array_filter(
            $occurrences,
            static fn(?array $details): bool => $details !== null && $details['starts_at'] > $now
        ));
        if ($future === []) {
            return null;
        }
        usort($future, static fn(array $a, array $b): int => strcmp($a['starts_at'], $b['starts_at']));
        return $this->notificationSeriesDetails($future[0], count($future));
    }

    private function notificationImpactAt(string $utc): string
    {
        return Recurrence::fromDatabase($utc)
            ->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i:s');
    }

    private function notificationDetailsChanged(array $before, array $after): bool
    {
        foreach ([
            'event_type', 'title', 'team_name', 'opponent', 'game_start_time', 'recurrence_rule',
            'starts_at', 'ends_at', 'resource_names', 'cabin_names',
        ] as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                return true;
            }
        }
        return false;
    }

    private function bookingChangeSummary(array $changes): string
    {
        $lines = [];
        $recurrenceChange = null;
        foreach ($changes as $change) {
            $before = $change['before'];
            $after = $change['after'];
            if ($before !== null && $after !== null
                && ($before['recurrence_rule'] ?? null) !== ($after['recurrence_rule'] ?? null)) {
                $recurrenceChange = 'Wiederholung: '
                    . $this->recurrenceDescription($before['recurrence_rule'] ?? null)
                    . ' → '
                    . $this->recurrenceDescription($after['recurrence_rule'] ?? null);
                break;
            }
        }
        if ($recurrenceChange !== null) {
            $lines[] = $recurrenceChange;
        }

        $series = count($changes) > 1;
        $modified = [];
        $added = [];
        $removed = [];
        foreach ($changes as $change) {
            $before = $change['before'];
            $after = $change['after'];
            if ($before === null) {
                $added[] = $this->notificationDateTimeLabel($after);
                continue;
            }
            if ($after === null) {
                $removed[] = $this->notificationDateTimeLabel($before);
                continue;
            }

            $fields = [];
            foreach ([
                'type_name' => 'Kategorie',
                'team_name' => 'Mannschaft',
                'opponent' => 'Gegner',
                'title' => ($after['event_type'] ?? '') === 'bus' ? 'Fahrtzweck' : 'Hinweis',
            ] as $field => $label) {
                if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                    $beforeValue = trim((string) ($before[$field] ?? ''));
                    $afterValue = trim((string) ($after[$field] ?? ''));
                    $fields[] = $label . ': ' . ($beforeValue !== '' ? $beforeValue : '—')
                        . ' → ' . ($afterValue !== '' ? $afterValue : '—');
                }
            }
            $dateLabel = $this->notificationDateLabel($before);
            $moved = $dateLabel !== $this->notificationDateLabel($after);
            if ($moved) {
                $dateLabel .= ' → ' . $this->notificationDateLabel($after);
            }
            if (($before['starts_at'] ?? null) !== ($after['starts_at'] ?? null)
                || ($before['ends_at'] ?? null) !== ($after['ends_at'] ?? null)) {
                if (!$series) {
                    $fields[] = 'Termin: ' . $this->notificationDateTimeLabel($before)
                        . ' → ' . $this->notificationDateTimeLabel($after);
                } elseif ($this->notificationTimeLabel($before) !== $this->notificationTimeLabel($after)) {
                    $fields[] = 'Uhrzeit: ' . $this->notificationTimeLabel($before)
                        . ' → ' . $this->notificationTimeLabel($after);
                }
            }
            foreach ([
                'game_start_time' => 'Anstoß',
                'resource_names' => 'Platz/Ressource',
                'cabin_names' => 'Kabine',
            ] as $field => $label) {
                if (($before[$field] ?? null) === ($after[$field] ?? null)) {
                    continue;
                }
                $beforeValue = trim((string) ($before[$field] ?? ''));
                $afterValue = trim((string) ($after[$field] ?? ''));
                if ($field === 'game_start_time') {
                    $beforeValue = $beforeValue === '' ? '' : substr($beforeValue, 0, 5) . ' Uhr';
                    $afterValue = $afterValue === '' ? '' : substr($afterValue, 0, 5) . ' Uhr';
                }
                $fields[] = $label . ': ' . ($beforeValue !== '' ? $beforeValue : '—')
                    . ' → ' . ($afterValue !== '' ? $afterValue : '—');
            }
            if ($fields === [] && !($series && $moved)) {
                continue;
            }
            if (!$series) {
                $lines[] = implode("\n", $fields);
                continue;
            }
            $key = ($moved ? '1' : '0') . implode("\n", $fields);
            $modified[$key]['moved'] = $moved;
            $modified[$key]['fields'] = $fields;
            $modified[$key]['dates'][] = $dateLabel;
        }

        // Termine mit identischen Änderungen werden gemeinsam aufgeführt.
        foreach ($modified as $group) {
            $count = count($group['dates']);
            $heading = ($count === 1 ? '1 Termin' : $count . ' Termine') . ($group['moved'] ? ' verschoben' : '') . ':';
            $block = [$heading, implode($group['moved'] ? "\n" : ', ', $group['dates'])];
            foreach ($group['fields'] as $field) {
                $block[] = '• ' . $field;
            }
            $lines[] = implode("\n", $block);
        }
        foreach ([
            ['Zusätzlicher Termin', 'Zusätzliche Termine', $added],
            ['Entfallender Termin', 'Entfallende Termine', $removed],
        ] as [$singular, $plural, $dates]) {
            if ($dates !== []) {
                $lines[] = count($dates) === 1
                    ? $singular . ': ' . $dates[0]
                    : $plural . ":\n" . implode("\n", $dates);
            }
        }

        return $lines === [] ? 'Keine weiteren Angaben geändert.' : implode("\n\n", $lines);
    }

    private function notificationDateLabel(array $details): string
    {
        $zone = new DateTimeZone('Europe/Berlin');
        $weekdays = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
        $label = static fn(DateTimeImmutable $date): string => $weekdays[(int) $date->format('w')]
            . ' ' . $date->format('d.m.Y');
        $start = Recurrence::fromDatabase((string) $details['starts_at'])->setTimezone($zone);
        $end = Recurrence::fromDatabase((string) $details['ends_at'])->setTimezone($zone);
        return $start->format('Y-m-d') === $end->format('Y-m-d')
            ? $label($start) : $label($start) . ' – ' . $label($end);
    }

    private function notificationTimeLabel(array $details): string
    {
        $zone = new DateTimeZone('Europe/Berlin');
        return Recurrence::fromDatabase((string) $details['starts_at'])->setTimezone($zone)->format('H:i')
            . '–' . Recurrence::fromDatabase((string) $details['ends_at'])->setTimezone($zone)->format('H:i') . ' Uhr';
    }

    private function notificationDateTimeLabel(array $details): string
    {
        $start = Recurrence::fromDatabase((string) $details['starts_at'])
            ->setTimezone(new DateTimeZone('Europe/Berlin'));
        $end = Recurrence::fromDatabase((string) $details['ends_at'])
            ->setTimezone(new DateTimeZone('Europe/Berlin'));
        $startLabel = $start->format('d.m.Y H:i');
        $endLabel = $start->format('Y-m-d') === $end->format('Y-m-d')
            ? $end->format('H:i') : $end->format('d.m.Y H:i');
        return $startLabel . '–' . $endLabel . ' Uhr';
    }

    private function recurrenceDescription(?string $encodedRule): string
    {
        if ($encodedRule === null || $encodedRule === '') {
            return 'Einzeltermin';
        }
        $rule = json_decode($encodedRule, true, 512, JSON_THROW_ON_ERROR);
        $frequency = match ($rule['frequency'] ?? '') {
            'daily' => 'täglich', 'weekly' => 'wöchentlich', 'monthly' => 'monatlich', 'yearly' => 'jährlich',
            default => 'Regeltermin',
        };
        $description = $frequency . ', Intervall: ' . (int) ($rule['interval'] ?? 1);
        if (!empty($rule['weekdays'])) {
            $days = ['MO' => 'Mo', 'TU' => 'Di', 'WE' => 'Mi', 'TH' => 'Do', 'FR' => 'Fr', 'SA' => 'Sa', 'SU' => 'So'];
            $description .= ', ' . implode(', ', array_map(
                static fn(string $day): string => $days[$day] ?? $day,
                $rule['weekdays']
            ));
        }
        if (($rule['limit_type'] ?? '') === 'until' && !empty($rule['until'])) {
            $description .= "\nbis " . Recurrence::parseLocalDateTime($rule['until'] . 'T00:00')->format('d.m.Y');
        } elseif (($rule['limit_type'] ?? '') === 'count') {
            $description .= ', ' . (int) ($rule['count'] ?? 0) . ' Termine';
        }
        return $description;
    }

    private function pendingRequestNotifications(int $groupId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT n.id, n.recipient_id, n.digest_at, n.next_attempt_at, n.force_delivery FROM booking_notifications n
             JOIN booking_occurrences o ON o.id = n.target_occurrence_id
             WHERE o.group_id = :group_id AND n.requires_action = 1
               AND n.heading IN ('Neue Buchungsanfrage', 'Buchungsanfrage geändert')
               AND n.status IN ('pending', 'sending')"
        );
        $statement->execute(['group_id' => $groupId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function refreshPendingRequestNotifications(array $groupIds, array $queued): array
    {
        if ($queued === []) {
            return [];
        }
        $ids = array_map('intval', array_column($queued, 'id'));
        $recipients = array_values(array_unique(array_map('intval', array_column($queued, 'recipient_id'))));
        $schedules = [];
        foreach ($queued as $notice) {
            $recipientId = (int) $notice['recipient_id'];
            if (!isset($schedules[$recipientId])) {
                $schedules[$recipientId] = [
                    'digest_at' => $notice['digest_at'],
                    'next_attempt_at' => $notice['next_attempt_at'],
                    'force_delivery' => (int) $notice['force_delivery'],
                ];
            } else {
                $schedules[$recipientId]['digest_at'] = min($schedules[$recipientId]['digest_at'], $notice['digest_at']);
                $schedules[$recipientId]['next_attempt_at'] = min(
                    $schedules[$recipientId]['next_attempt_at'], $notice['next_attempt_at']
                );
                $schedules[$recipientId]['force_delivery'] = max(
                    $schedules[$recipientId]['force_delivery'], (int) $notice['force_delivery']
                );
            }
        }
        $this->pdo->prepare(
            "UPDATE booking_notifications SET status = 'cancelled'
             WHERE status IN ('pending', 'sending') AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')'
        )->execute($ids);

        $open = $this->pdo->prepare(
            "SELECT o.id, o.starts_at, o.ends_at, o.event_type, o.title, o.team_name,
                    o.opponent, o.game_start_time, o.private_notes,
                    (SELECT GROUP_CONCAT(a.resource_id ORDER BY a.resource_id)
                     FROM booking_resource_assignments a
                     WHERE a.occurrence_id = o.id AND a.status = 'pending') AS pending_resources
             FROM booking_occurrences o
             WHERE o.group_id = :group_id AND o.starts_at > UTC_TIMESTAMP() AND EXISTS (
                 SELECT 1 FROM booking_resource_assignments a
                 WHERE a.occurrence_id = o.id AND a.status = 'pending'
             ) ORDER BY o.starts_at, o.id"
        );
        $errors = [];
        foreach (array_unique($groupIds) as $groupId) {
            $open->execute(['group_id' => $groupId]);
            $openOccurrences = $open->fetchAll(PDO::FETCH_ASSOC);
            $occurrenceIds = array_map('intval', array_column($openOccurrences, 'id'));
            if ($occurrenceIds === []) {
                continue;
            }
            $details = $this->requestNotificationDetails($occurrenceIds[0], true);
            if ($details === null) {
                continue;
            }
            $details = $this->notificationSeriesDetails($details, count($occurrenceIds));
            $matchesRule = false;
            if (count($occurrenceIds) > 1 && !empty($details['recurrence_rule'])) {
                $rule = json_decode($details['recurrence_rule'], true, 512, JSON_THROW_ON_ERROR);
                $zone = new DateTimeZone('Europe/Berlin');
                $start = Recurrence::fromDatabase($openOccurrences[0]['starts_at'])->setTimezone($zone);
                $end = Recurrence::fromDatabase($openOccurrences[0]['ends_at'])->setTimezone($zone);
                if (($rule['limit_type'] ?? '') !== 'until' || ($rule['until'] ?? '') >= $start->format('Y-m-d')) {
                    $schedule = Recurrence::generate($start, $end, $rule);
                    $matchesRule = count($schedule) === count($openOccurrences);
                    foreach ($openOccurrences as $index => $occurrence) {
                        if (!$matchesRule
                            || Recurrence::toDatabase($schedule[$index]['start']) !== $occurrence['starts_at']
                            || Recurrence::toDatabase($schedule[$index]['end']) !== $occurrence['ends_at']) {
                            $matchesRule = false;
                            break;
                        }
                        foreach (['event_type', 'title', 'team_name', 'opponent', 'game_start_time',
                            'private_notes', 'pending_resources'] as $field) {
                            if ($occurrence[$field] !== $openOccurrences[0][$field]) {
                                $matchesRule = false;
                                break 2;
                            }
                        }
                    }
                }
            }
            if (count($occurrenceIds) > 1 && !$matchesRule) {
                $occurrences = [];
                foreach ($occurrenceIds as $id) {
                    $occurrence = $this->requestNotificationDetails($id, true);
                    if ($occurrence !== null) {
                        $occurrence['recurrence_rule'] = null;
                        $description = $this->requestEmailDetails($occurrence, true)['text'];
                        if (trim((string) $occurrence['title']) !== '') {
                            $description .= "\nHinweis: " . $occurrence['title'];
                        }
                        $occurrences[] = $description;
                    }
                }
                $details['pending_occurrences'] = implode("\n\n", $occurrences);
            }
            if (!$matchesRule) {
                $details['recurrence_rule'] = null;
            }
            $errors = array_merge($errors, $this->notifyApprovers(
                'updated', $occurrenceIds[0], $details, $recipients, false, $schedules, false
            ));
        }
        return $errors;
    }

    private function notifyTeamTrainers(
        array $details,
        string $heading,
        string $body,
        string $impactAt,
        ?int $targetOccurrenceId,
        int $excludeUserId = 0
    ): array {
        $teamNames = array_values(array_unique(array_filter(array_map(
            static fn(mixed $name): string => trim((string) $name),
            [$details['team_name'] ?? '', $details['previous_team_name'] ?? '']
        ))));
        $recipients = [];
        if ($teamNames !== []) {
            $placeholders = implode(',', array_fill(0, count($teamNames), '?'));
            $statement = $this->pdo->prepare(
                "SELECT DISTINCT u.id, u.email, u.name
                 FROM users u
                 JOIN user_teams ut ON ut.user_id = u.id
                 JOIN teams t ON t.id = ut.team_id
                 WHERE u.status = 'active' AND u.role = 'trainer'
                   AND t.name IN ({$placeholders})"
            );
            $statement->execute($teamNames);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $recipient) {
                $recipients[(int) $recipient['id']] = $recipient;
            }
        }

        $requesterId = (int) ($details['requester_id'] ?? 0);
        if ($requesterId > 0) {
            $statement = $this->pdo->prepare(
                "SELECT id, email, name FROM users
                 WHERE id = :id AND role = 'trainer' AND status = 'active'"
            );
            $statement->execute(['id' => $requesterId]);
            $requester = $statement->fetch(PDO::FETCH_ASSOC);
            if ($requester !== false) {
                $recipients[(int) $requester['id']] = $requester;
            }
        }

        $errors = [];
        $icon = ($details['event_type'] ?? '') === 'bus' ? 'vehicle' : 'pitch';
        foreach ($recipients as $recipient) {
            if ((int) $recipient['id'] === $excludeUserId) {
                continue;
            }
            try {
                $errors = array_merge($errors, $this->notifications->notify(
                    $recipient,
                    $heading,
                    $heading,
                    $icon,
                    $body,
                    $this->notificationImpactAt($impactAt),
                    $targetOccurrenceId,
                    false,
                    null,
                    $this->pushNotificationsEnabled
                ));
            } catch (Throwable $exception) {
                error_log('Trainer booking notification failed: ' . $exception->getMessage());
                $errors[] = $recipient['email'] . ': Die Benachrichtigung konnte nicht vorgemerkt werden.';
            }
        }
        return $errors;
    }

    private function requestEmailDetails(array $details, bool $includeNotes): array
    {
        $start = Recurrence::fromDatabase($details['starts_at'])
            ->setTimezone(new DateTimeZone('Europe/Berlin'));
        $end = Recurrence::fromDatabase($details['ends_at'])
            ->setTimezone(new DateTimeZone('Europe/Berlin'));
        $dateLabel = $start->format('d.m.Y');
        if ($start->format('Y-m-d') !== $end->format('Y-m-d')) {
            $dateLabel .= ' – ' . $end->format('d.m.Y');
        }
        $dateField = !empty($details['recurrence_rule']) || (int) ($details['affected_count'] ?? 1) > 1
            ? 'Datum (erster Termin)' : 'Datum';
        $fields = [
            ['Kategorie', (string) $details['type_name']],
            ['Mannschaft', trim((string) ($details['team_name'] ?? ''))],
            ['Gegner', trim((string) ($details['opponent'] ?? ''))],
            [$dateField, $dateLabel],
            ['Uhrzeit', $start->format('H:i') . ' – ' . $end->format('H:i') . ' Uhr'],
            ['Betroffene Termine', (int) ($details['affected_count'] ?? 1) > 1 ? (string) $details['affected_count'] : ''],
        ];
        if (($details['event_type'] ?? '') === 'match' && !empty($details['game_start_time'])) {
            $fields[] = ['Anstoß', substr((string) $details['game_start_time'], 0, 5) . ' Uhr'];
        }
        $fields[] = [
            'Ressource',
            trim((string) ($details['resource_names'] ?? '')) ?: 'Keine Ressource angegeben',
        ];
        $fields[] = ['Kabinen', trim((string) ($details['cabin_names'] ?? ''))];
        if (!empty($details['recurrence_rule'])) {
            $fields[] = ['Wiederholung', $this->recurrenceDescription($details['recurrence_rule'])];
        }
        $fields[] = ['Interne Notiz', $includeNotes ? trim((string) ($details['private_notes'] ?? '')) : ''];
        $textLines = [];
        foreach ($fields as [$label, $value]) {
            if ($value === '') {
                continue;
            }
            $textLines[] = $label === 'Datum (erster Termin)'
                ? "Datum: {$value}\n(erster Termin)"
                : $label . ': ' . $value;
        }

        return [
            'text' => implode("\n", $textLines),
            'fields' => $fields,
        ];
    }

    private function bookingNoticeBody(array $details, string $intro, bool $includeNotes = false, array $extraFields = []): string
    {
        $fields = $this->requestEmailDetails($details, $includeNotes)['fields'];
        $category = implode(' / ', array_filter(
            [$fields[0][1], $fields[1][1]],
            static fn(string $value): bool => $value !== ''
        ));
        $firstAppointment = $fields[3][0] !== 'Datum';
        $fields[3][0] = 'Datum / Uhrzeit';
        $fields[3][1] .= ', ' . $fields[4][1];
        if ($firstAppointment) {
            $fields[3][1] .= "\n(erster Termin)";
        }
        unset($fields[0], $fields[1], $fields[4]);
        $note = trim((string) ($details['title'] ?? ''));
        if ($note !== '') {
            $fields[] = [($details['event_type'] ?? '') === 'bus' ? 'Fahrtzweck' : 'Hinweis', $note];
        }
        $fields = array_merge([['Kategorie', $category]], array_values($fields), $extraFields);
        $fields = array_values(array_filter($fields, static fn(array $field): bool => $field[1] !== ''));
        return BookingNotificationService::noticeBody($intro, $fields);
    }

    private function notifyApprovers(
        string $action,
        ?int $targetOccurrenceId,
        ?array $details = null,
        ?array $recipientIds = null,
        bool $cancelExisting = true,
        array $deliverySchedules = [],
        bool $queuePush = true,
        bool $queueMail = true
    ): array {
        if (!in_array($action, ['created', 'updated', 'deleted', 'cancelled'], true)) {
            throw new RuntimeException('Der Benachrichtigungsanlass ist ungültig.');
        }
        if ($details === null && $targetOccurrenceId !== null) {
            $details = $this->requestNotificationDetails($targetOccurrenceId);
        }
        if ($details === null) {
            return [];
        }
        if ($cancelExisting && in_array($action, ['created', 'updated'], true)) {
            $this->notifications->cancelPendingActionNotifications(
                (int) ($details['id'] ?? $targetOccurrenceId ?? 0),
                isset($details['change_kind']) ? 'change' : 'booking'
            );
        }

        $recipients = $this->pdo->query(
            "SELECT DISTINCT id, email, name
             FROM users
             WHERE status = 'active'
               AND role IN ('admin', 'manager')"
        )->fetchAll();
        if ($recipientIds !== null) {
            $recipients = array_values(array_filter(
                $recipients,
                static fn(array $recipient): bool => in_array((int) $recipient['id'], $recipientIds, true)
            ));
        }
        $errors = [];
        $icon = ($details['event_type'] ?? '') === 'bus' ? 'vehicle' : 'pitch';
        $actionLabels = [
            'created' => ['subject' => 'Neue Buchungsanfrage', 'heading' => 'Neue Buchungsanfrage'],
            'updated' => ['subject' => 'Buchungsanfrage geändert', 'heading' => 'Buchungsanfrage geändert'],
            'deleted' => ['subject' => 'Buchungsanfrage gelöscht', 'heading' => 'Buchungsanfrage gelöscht'],
            'cancelled' => ['subject' => 'Bestätigte Buchung storniert', 'heading' => 'Bestätigte Buchung storniert'],
        ];
        $label = $actionLabels[$action];
        if (isset($details['change_kind'])) {
            $requestName = $details['change_kind'] === 'cancel' ? 'Stornierungsanfrage' : 'Änderungsanfrage';
            $label = [
                'subject' => $action === 'updated' ? $requestName . ' geändert' : 'Neue ' . $requestName,
                'heading' => $action === 'updated' ? $requestName . ' geändert' : 'Neue ' . $requestName,
            ];
        }
        $plainRequester = (string) ($details['requester_name'] ?? '');
        $affectedCount = max(1, (int) ($details['affected_count'] ?? 1));
        $intro = match ($action) {
            'deleted' => $affectedCount === 1
                ? 'eine Buchungsanfrage wurde gelöscht.'
                : 'eine Buchungsanfrage mit ' . $affectedCount . ' Terminen wurde gelöscht.',
            'cancelled' => 'eine bestätigte Buchung wurde storniert.',
            'created' => 'eine neue Buchungsanfrage wartet auf Bearbeitung.',
            default => 'eine Buchungsanfrage wurde geändert.',
        };
        if (isset($details['change_kind'])) {
            $intro = $action === 'updated'
                ? 'eine Anfrage für eine bestätigte Buchung wurde aktualisiert.'
                : 'eine Anfrage für eine bestätigte Buchung wartet auf Bearbeitung.';
        }
        foreach ($recipients as $recipient) {
            try {
                $extraFields = [['Angefragt von', $plainRequester !== '' ? $plainRequester : '—']];
                if (isset($details['proposed_changes'])) {
                    $extraFields[] = ['Angefragte Änderung', $details['proposed_changes']];
                }
                if (isset($details['pending_occurrences'])) {
                    $extraFields[] = ['Offene Termine', $details['pending_occurrences']];
                }
                $body = $this->bookingNoticeBody($details, $intro, true, $extraFields);
                $errors = array_merge($errors, $this->notifications->notify(
                    $recipient,
                    $label['subject'],
                    $label['heading'],
                    $icon,
                    $body,
                    $this->notificationImpactAt((string) ($details['impact_at'] ?? $details['starts_at'])),
                    $targetOccurrenceId,
                    in_array($action, ['created', 'updated'], true),
                    $deliverySchedules[(int) $recipient['id']] ?? null,
                    $queuePush && $this->pushNotificationsEnabled,
                    $queueMail
                ));
            } catch (Throwable $exception) {
                error_log('Booking notification failed: ' . $exception->getMessage());
                $errors[] = $recipient['email'] . ': Die Benachrichtigung konnte nicht vorgemerkt werden.';
            }
        }

        return $errors;
    }

    private function notifyRequesterOfRequest(array $details, string $state, string $reason = ''): array
    {
        $email = trim((string) ($details['requester_email'] ?? ''));
        if ((int) ($details['requester_id'] ?? 0) <= 0) {
            return [];
        }

        $stateLabels = [
            'freigegeben' => [
                'message' => 'deine Buchungsanfrage wurde freigegeben.',
            ],
            'abgelehnt' => [
                'message' => 'deine Buchungsanfrage wurde abgelehnt.',
            ],
            'gelöscht' => [
                'message' => 'deine Buchungsanfrage wurde gelöscht.',
            ],
            'Buchung gelöscht' => [
                'message' => 'deine Buchung wurde gelöscht.',
            ],
            'Ressource entfernt' => [
                'message' => 'die angegebene Ressource wurde aus deiner Buchung entfernt.',
            ],
            'Kabine entfernt' => [
                'message' => 'die angegebene Kabine wurde aus deiner Buchung entfernt.',
            ],
        ];
        if (!isset($stateLabels[$state])) {
            throw new RuntimeException('Der Status der Anfragebenachrichtigung ist ungültig.');
        }

        $icon = $state === 'Kabine entfernt' ? 'cabin' : (($details['event_type'] ?? '') === 'bus' ? 'vehicle' : 'pitch');
        $name = trim((string) ($details['requester_name'] ?? ''));
        $heading = match ($state) {
            'Buchung gelöscht' => 'Buchung gelöscht',
            'Ressource entfernt' => 'Buchung geändert: Ressource entfernt',
            'Kabine entfernt' => 'Kabinenbelegung geändert',
            default => 'Buchungsanfrage ' . $state,
        };
        if (isset($details['change_kind'])) {
            $requestName = $details['change_kind'] === 'cancel' ? 'Stornierungsanfrage' : 'Änderungsanfrage';
            $heading = $requestName . ' ' . $state;
            $stateLabels[$state]['message'] = 'deine ' . $requestName . ' wurde ' . $state . '.';
        }
        $reason = trim($reason);
        $label = $stateLabels[$state];
        return $this->notifications->notify(
            [
                'id' => (int) $details['requester_id'],
                'email' => $email,
                'name' => $name,
            ],
            $heading,
            $heading,
            $icon,
            $this->bookingNoticeBody(
                $details, $label['message'], ($details['requester_status'] ?? '') === 'active',
                $reason === '' ? [] : [['Begründung', $reason]]
            ),
            $this->notificationImpactAt((string) $details['starts_at']),
            in_array($state, ['freigegeben', 'abgelehnt'], true) && isset($details['id'])
                && !($state === 'freigegeben' && ($details['change_kind'] ?? '') === 'cancel')
                ? (int) $details['id'] : null,
            false,
            null,
            $this->pushNotificationsEnabled
        );
    }

    private function notifyRequesterOfApprovedChange(array $details, array $change): array
    {
        $email = trim((string) ($details['requester_email'] ?? ''));
        if ((int) ($details['requester_id'] ?? 0) <= 0) {
            return [];
        }

        $requestName = isset($details['change_kind']) ? 'Änderungsanfrage' : 'Buchungsanfrage';
        $subject = $requestName . ' freigegeben – Änderungen';
        $heading = $requestName . ' freigegeben';
        $icon = ($details['event_type'] ?? '') === 'bus' ? 'vehicle' : 'pitch';
        return $this->notifications->notify(
            [
                'id' => (int) $details['requester_id'],
                'email' => $email,
                'name' => (string) ($details['requester_name'] ?? ''),
            ],
            $subject,
            $heading,
            $icon,
            $this->bookingNoticeBody(
                $details,
                "Deine {$requestName} wurde freigegeben. Änderungen sind mit alt → neu gekennzeichnet:",
                ($details['requester_status'] ?? '') === 'active',
                [['Änderungen', (string) ($change['requester_body'] ?? $change['body'])]]
            ),
            $this->notificationImpactAt((string) $change['impact_at']),
            $change['target_occurrence_id'],
            false,
            null,
            $this->pushNotificationsEnabled
        );
    }

    private function normalizeIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn(int $id): bool => $id > 0
        )));
    }

    private function deleteOverrideReferences(array $assignmentIds): void
    {
        if ($assignmentIds === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($assignmentIds), '?'));
        $this->pdo->prepare(
            "DELETE FROM booking_overrides
             WHERE new_assignment_id IN ({$placeholders})
                OR conflicting_assignment_id IN ({$placeholders})"
        )->execute(array_merge($assignmentIds, $assignmentIds));
    }

    private function requiredTitle(mixed $value, bool $optional = false, bool $isBus = false): string
    {
        $title = trim((string) ($value ?? ''));
        if ($title === '' || preg_match('/[^\s\p{Z}]/u', $title) !== 1) {
            if ($optional && !$isBus) {
                return '';
            }
            throw new RuntimeException($isBus
                ? 'Bitte gib einen Fahrtzweck an.'
                : 'Bitte gib eine Mannschaft oder einen Hinweis an.');
        }
        if (mb_strlen($title) > 180) {
            throw new RuntimeException(($isBus ? 'Fahrtzweck' : 'Hinweis') . ' darf höchstens 180 Zeichen lang sein.');
        }

        return $title;
    }

    private function optionalText(mixed $value, int $maxLength): ?string
    {
        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > $maxLength) {
            throw new RuntimeException("Ein Eingabefeld darf höchstens {$maxLength} Zeichen lang sein.");
        }

        return $text;
    }

    private static function publicTitle(array $row): string
    {
        return implode(' – ', array_filter([
            trim((string) ($row['opponent'] ?? '')),
            trim((string) ($row['title'] ?? '')),
        ], static fn(string $value): bool => $value !== ''));
    }
}
