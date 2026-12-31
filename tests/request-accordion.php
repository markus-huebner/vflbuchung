<?php
declare(strict_types=1);

require dirname(__DIR__) . '/www/vendor/autoload.php';

use App\Views;

function expectAccordion(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$request = [
    'assignment_id' => 42, 'occurrence_id' => 9, 'occurrence_ids' => '9,10',
    'group_id' => 5, 'pending_assignment_ids' => '42,43', 'is_series_summary' => 1,
    'occurrence_count' => 2, 'event_type' => 'training', 'resource_names' => 'Platz 1',
    'title' => 'Ein langer <Hinweis>', 'team_name' => 'U17', 'cabins' => 'Kabine 1',
    'starts_at' => '2026-10-24 13:07:00', 'ends_at' => '2026-10-24 15:03:00',
    'requester_name' => 'Trainer', 'rejection_reason' => 'Nicht möglich',
];
$change = [
    'id' => 17, 'occurrence_id' => 9, 'requester_id' => 1, 'kind' => 'change',
    'scope' => 'one', 'version' => 'v1', 'title' => 'Geänderter Termin', 'team_name' => 'U17',
    'opponent' => null,
    'requester_name' => 'Trainer', 'rejection_reason' => 'Nicht möglich',
    'original' => ['starts_at' => '2026-10-24 13:07:00', 'ends_at' => '2026-10-24 15:03:00'],
    'original_type_name' => 'Training', 'original_resource_names' => ['Platz 1'],
    'snapshot' => ['occurrences' => [['id' => 9]]],
    'payload' => ['starts_at' => '2026-10-25T14:15', 'ends_at' => '2026-10-25T16:30',
        'event_type' => 'training', 'frequency' => 'none'],
    'proposed_type_name' => 'Training', 'resource_names' => ['Platz 2'],
];

foreach (['trainer', 'manager'] as $role) {
    foreach (['pitch', 'bus'] as $type) {
        foreach (['pending' => 'Offen', 'confirmed' => 'Bestätigt', 'rejected' => 'Abgelehnt', 'withdrawn' => 'Zurückgezogen'] as $state => $label) {
            $changeState = $state === 'confirmed' ? 'approved' : $state;
            $document = new DOMDocument();
            $document->loadHTML('<?xml encoding="UTF-8">' . Views::dashboard(
                ['id' => 1, 'role' => $role],
                [array_replace($request, ['assignment_status' => $state, 'resource_type' => $type])],
                'csrf', '', true, true, 1, 1, 1, 10, '/',
                [array_replace($change, ['status' => $changeState, 'payload' => array_replace(
                    $change['payload'], ['event_type' => $type === 'bus' ? 'bus' : 'training']
                )])]
            ), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $rows = '//article[contains(concat(" ", normalize-space(@class), " "), " request-row ")]';
            expectAccordion($xpath->query('//aside[@id="request-dashboard"]/p[contains(normalize-space(), "Alle Buchungs- und Änderungsanfragen mit ihrem aktuellen Status.")]')->length === 0,
                'Do not show the all-requests description above the compact request list.');
            expectAccordion($xpath->query($rows . '/button[@data-request-summary]/span[@role="img"]')->length === ($state === 'withdrawn' ? 1 : 2)
                && $xpath->query($rows . '/div[@data-request-summary]/span[@role="img"]')->length === ($state === 'withdrawn' ? 1 : 0)
                && $xpath->query($rows . '/div[contains(@class, "request-row-details")][not(@hidden)]')->length === 2,
                "$role/$type/$state: Both request types must show their status and details.");
            expectAccordion($xpath->query($rows . '/*[@data-request-summary]//button')->length === 0,
                'Action buttons must not be nested in the summary.');
            expectAccordion($xpath->query($rows . '/div[contains(@class, "request-row-details")]/div[contains(@class, "request-row-layout")]//*[contains(text(), "Nicht möglich")]')->length === 2,
                'Reasons must be visible in both request types.');
            expectAccordion($xpath->query($rows . '/*[@data-request-summary]//*[contains(text(), "Nicht möglich")]')->length === 0,
                'Additional details must not appear in the collapsed summary.');
            expectAccordion($xpath->query('//article[@data-request-key="booking-9"]/*[@data-request-summary]/span[@aria-label="' . $label . '"]')->length === 1,
                "$state: The status icon must have the correct accessible label.");
            expectAccordion($xpath->query('//article[@data-request-key="booking-9"]/*[@data-request-summary][contains(., "Platz 1")]')->length === 1
                && $xpath->query('//article[@data-request-key="booking-9"]//strong[contains(text(), "<Hinweis>")]')->length >= 1,
                'The summary must retain the resource and safely render the title.');
            expectAccordion($xpath->query('//article[@data-request-key="booking-9"]/button[@data-request-summary][@data-dashboard-jump][@data-resource-type="' . $type . '"]')->length === ($state === 'withdrawn' ? 0 : 1)
                && $xpath->query('//article[@data-request-key="change-17"]/button[@data-request-summary][@data-dashboard-jump][@data-resource-type="' . $type . '"]')->length === 1,
                'The summary must target the right calendar resource type when navigation is available.');
            expectAccordion($xpath->query($rows . '/button[@data-request-toggle]')->length === 0,
                'Request details must not require expansion.');
            expectAccordion($xpath->query($rows . '/button[contains(@class, "request-calendar-jump")][@aria-label]')->length === 2
                && $xpath->query('//article[@data-request-key="booking-9"]/button[contains(@class, "request-calendar-jump")][@disabled]')->length === ($state === 'withdrawn' ? 1 : 0),
                'Each entry needs a calendar icon, disabled when its target is unavailable.');
            $bookingDetails = $xpath->query('//article[@data-request-key="booking-9"]/div[contains(@class, "request-row-details")]')->item(0)->textContent;
            expectAccordion(!str_contains($bookingDetails, 'Ein langer <Hinweis>')
                && !str_contains($bookingDetails, 'Platz 1')
                && !str_contains($bookingDetails, '24.10.2026')
                && str_contains($bookingDetails, 'Kabine 1'),
                'Expanded booking details must not repeat the title, date or resources shown in the summary.');
            $changeDetails = $xpath->query('//article[@data-request-key="change-17"]/div[contains(@class, "request-row-details")]')->item(0)->textContent;
            expectAccordion(!str_contains($changeDetails, 'Geänderter Termin')
                && !str_contains($changeDetails, '25.10.2026 14:15')
                && !str_contains($changeDetails, 'Platz 2')
                && str_contains($changeDetails, '16:30'),
                'Expanded change details must omit summary information while retaining the requested end.');
            if ($state === 'pending') {
                $action = $role === 'trainer' ? 'data-request-edit' : 'data-request-approve';
                expectAccordion($xpath->query('//article[@data-request-key="booking-9"]/div[contains(@class, "request-row-details")][not(@hidden)]//button[@' . $action . ']')->length === 1,
                    "$role: Pending request actions must remain available.");
                $changeAction = $role === 'trainer' ? 'booking-change-delete' : 'booking-change-decision';
                expectAccordion($xpath->query('//article[@data-request-key="change-17"]/div[contains(@class, "request-row-details")][not(@hidden)]//form[contains(@action, "' . $changeAction . '")]')->length >= 1,
                    "$role: Pending change request actions must remain available.");
            }
        }
    }
}
foreach (['pitch', 'bus'] as $type) {
    foreach (['confirmed', 'rejected', 'withdrawn'] as $state) {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . Views::dashboard(
            ['id' => 1, 'role' => 'trainer'],
            [array_replace($request, ['assignment_status' => $state, 'resource_type' => $type,
                'cabins' => '', 'rejection_reason' => ''])],
            'csrf'
        ), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        expectAccordion($xpath->query('//article[@data-request-key="booking-9"]/div[contains(@class, "request-row-details")]')->length === 0
            && $xpath->query('//article[@data-request-key="booking-9"]/button[@data-request-toggle]')->length === 0
            && $xpath->query('//article[@data-request-key="booking-9"]/button[contains(@class, "request-calendar-jump")]')->length === 1,
            "$type/$state: Do not add an empty details section.");
    }
}
$document = new DOMDocument();
$document->loadHTML('<?xml encoding="UTF-8">' . Views::dashboard(
    ['id' => 1, 'role' => 'trainer'],
    [array_replace($request, ['assignment_status' => 'confirmed', 'resource_type' => 'pitch',
        'cabins' => '', 'rejection_reason' => '', 'private_notes' => 'Nur intern <Notiz>'])],
    'csrf'
), LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($document);
expectAccordion($xpath->query('//article[@data-request-key="booking-9"]/div[contains(@class, "request-row-details")][not(@hidden)]//*[contains(text(), "Nur intern <Notiz>")]')->length === 1,
    'A private note must be visible and safely escaped.');
echo "Request overview checks passed.\n";
