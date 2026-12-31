<?php
declare(strict_types=1);

require dirname(__DIR__) . '/www/vendor/autoload.php';

use App\Views;
use App\BookingService;
use App\BookingTypeService;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function colorHue(string $hex): float
{
    [$red, $green, $blue] = array_map(
        static fn(int $offset): float => hexdec(substr($hex, $offset, 2)) / 255,
        [1, 3, 5]
    );
    $maximum = max($red, $green, $blue);
    $delta = $maximum - min($red, $green, $blue);
    if ($delta === 0.0) {
        return 0.0;
    }
    if ($maximum === $red) {
        $hue = fmod(($green - $blue) / $delta, 6);
    } elseif ($maximum === $green) {
        $hue = ($blue - $red) / $delta + 2;
    } else {
        $hue = ($red - $green) / $delta + 4;
    }
    return fmod($hue * 60 + 360, 360);
}

function colorLuminance(string $hex): float
{
    [$red, $green, $blue] = array_map(
        static fn(int $offset): float => hexdec(substr($hex, $offset, 2)) / 255,
        [1, 3, 5]
    );
    $linear = array_map(
        static fn(float $channel): float => $channel <= 0.04045
            ? $channel / 12.92
            : (($channel + 0.055) / 1.055) ** 2.4,
        [$red, $green, $blue]
    );
    return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
}

function checkDateTimeFields(DOMXPath $xpath, string $form): void
{
    check(
        $xpath->query($form . '//input[@type="datetime-local"]')->length === 0,
        'Booking dates and times must be selected separately.'
    );
    $dates = $xpath->query($form . '//input[@data-booking-date]');
    check(
        $dates->length === 1
            && $dates->item(0)->getAttribute('type') === 'date'
            && $dates->item(0)->hasAttribute('required'),
        'Booking forms must have exactly one required date field.'
    );
    check(
        $xpath->query($form . '//input[@data-booking-multi-day][@type="checkbox"]')->length === 1
            && $xpath->query($form . '//input[@data-booking-end-date][@type="date"]')->length === 1
            && $xpath->query($form . '//*[@data-booking-end-date-wrap][@hidden]')->length === 1
            && $xpath->evaluate('string(' . $form . '//input[@data-booking-multi-day]/following-sibling::span[1])') === 'mehrtägig'
            && $xpath->query($form . '//input[@data-booking-multi-day]/ancestor::label/following-sibling::div[@class="row g-2 booking-date-fields"]')->length === 1,
        'Booking forms must offer an optional multi-day end date.'
    );
    check(
        $xpath->query($form . '//input[@name="game_start_time"][@type="text"][@data-booking-time="game"][@data-game-start-time][@disabled]')->length === 1
            && $xpath->query($form . '//input[@name="game_start_time"]/ancestor::*[@data-time-picker][@data-time-picker-align="left"]//*[@data-time-picker-trigger][@aria-controls="game-start-time-menu"]')->length === 1
            && $xpath->query($form . '//input[@name="game_start_time"]/following::*[@id="game-start-time-menu"][@role="menu"]')->length === 1
            && $xpath->query($form . '//input[@name="game_start_time"][@required]')->length === 0,
        'Anstoß must use the shared editable time-picker field and remain conditionally required.'
    );
    $fieldOrder = $xpath->query($form . '//*[@data-booking-dates]//*[@data-booking-start-date-wrap] | '
        . $form . '//*[@data-booking-dates]//*[@data-booking-time-wrap] | '
        . $form . '//*[@data-booking-dates]//*[@data-booking-end-date-wrap]');
    check(
        $fieldOrder->length === 4
            && $fieldOrder->item(0)->hasAttribute('data-booking-start-date-wrap')
            && $fieldOrder->item(1)->getAttribute('data-booking-time-wrap') === 'start'
            && $fieldOrder->item(2)->hasAttribute('data-booking-end-date-wrap')
            && $fieldOrder->item(3)->getAttribute('data-booking-time-wrap') === 'end',
        'Date and time fields must be ordered as start date, start time, end date, end time.'
    );
    $dateId = $dates->item(0)->getAttribute('id');
    check(
        $xpath->query($form . '//label[@for="' . $dateId . '"]')->length === 1
            && $xpath->evaluate('string(' . $form . '//label[@for="' . $dateId . '"]/span[@data-booking-date-label-single])') === 'Datum'
            && $xpath->evaluate('string(' . $form . '//label[@for="' . $dateId . '"]/span[@data-booking-date-label-multi])') === 'Startdatum',
        "$dateId: Missing date labels."
    );
    foreach (['start', 'end'] as $part) {
        $inputs = $xpath->query($form . '//input[@data-booking-time="' . $part . '"]');
        check(
            $inputs->length === 1
                && $inputs->item(0)->getAttribute('type') === 'text'
                && $inputs->item(0)->hasAttribute('required'),
            "$part: Missing required time input."
        );
        $id = $inputs->item(0)->getAttribute('id');
        check(
            $xpath->evaluate('string(' . $form . '//label[@for="' . $id . '"])') === ($part === 'start' ? 'Beginn' : 'Ende'),
            "$id: Time field must be labelled " . ($part === 'start' ? 'Beginn' : 'Ende') . '.'
        );
        check(
            $inputs->item(0)->getAttribute('pattern') === '(?:[01][0-9]|2[0-3]):[0-5][0-9]'
                && $inputs->item(0)->getAttribute('maxlength') === '5'
                && $inputs->item(0)->getAttribute('placeholder') === 'HH:MM'
                && $inputs->item(0)->getAttribute('inputmode') === 'text'
                && !$inputs->item(0)->hasAttribute('title'),
            "$part: Allow keyboard entry of any valid minute in 24-hour format."
        );
    }
    check(
        $xpath->query($form . '//div[@data-time-picker]')->length === 3
            && $xpath->query($form . '//button[@data-time-picker-trigger][@aria-haspopup="menu"]')->length === 3
            && $xpath->query($form . '//div[contains(@class, "time-picker-menu")][@role="menu"][@hidden]')->length === 3,
        'Provide a quarter-hour suggestion menu for all booking time fields.'
    );
    check(
        $xpath->query($form . '//text()[contains(., "minutengenau")]')->length === 0,
        'Do not show the removed time-format hint.'
    );
    foreach (['starts_at', 'ends_at'] as $name) {
        check(
            $xpath->query($form . '//input[@type="hidden" and @name="' . $name . '"]')->length === 1,
            "$name: Preserve the booking API field."
        );
    }
}

function checkRequiredTitle(DOMXPath $xpath, string $form, bool $checkNonWhitespace = true): void
{
    $fields = $xpath->query($form . '//textarea[@name="combined_title"]');
    check($fields->length === 1, 'The dialog must offer one title field.');
    $field = $fields->item(0);
    check($field instanceof DOMElement, 'The title field must be a textarea element.');
    check($field->hasAttribute('required'), 'The note field must be required.');
    if ($checkNonWhitespace) {
        check(
            $field->hasAttribute('data-required-non-whitespace'),
            'Whitespace-only note values must be rejected.'
        );
    }
    check($field->getAttribute('rows') === '1', 'The note field must start on one line.');
    check(
        $xpath->evaluate('string(' . $form . '//label[@for="' . $field->getAttribute('id') . '"])') === 'Hinweis',
        'The title field must be labelled Hinweis.'
    );
    check(
        $xpath->query($form . '//select[@name="team_id"]')->length === 1,
        'The team must be selected in its own field.'
    );
}

foreach (['trainer', 'manager', 'admin'] as $role) {
    $html = Views::calendar(['role' => $role], 'test-csrf', []);
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $form = '//*[@id="booking-form"]';
    $trainer = $role === 'trainer';
    check(
        $xpath->query('//*[@id="delete-period-form" or @data-delete-period-open]')->length === 0,
        "$role: Period deletion belongs in the shared account menu, not the calendar."
    );

    check(
        $xpath->evaluate('string(' . $form . '//*[@id="booking-dialog-title"])')
            === ($trainer ? 'Platzbelegung anfragen' : 'Platzbelegung anlegen'),
        "$role: Incorrect pitch booking dialog title."
    );
    check(
        $xpath->evaluate('string(' . $form . '/@data-user-role)') === $role,
        "$role: The booking form must expose the current role for role-specific labels."
    );
    $bookingChoices = [];
    foreach ($xpath->query('//*[@id="booking-create-menu"]//*[@data-booking-option]') as $option) {
        $bookingChoices[] = trim($option->textContent);
    }
    check(
        $bookingChoices === ($trainer
            ? ['Platz anfragen', 'Fahrzeug anfragen']
            : ['Platzbuchung', 'Fahrzeugbuchung']),
        "$role: Incorrect booking menu option labels."
    );
    check(
        $xpath->query($form . '//*[@id="booking-selection"]')->length === 0,
        "$role: The obsolete booking selection is still displayed."
    );
    check(
        $xpath->query($form . '//*[@name="match_venue"]')->length === 0
            && $xpath->query($form . '//*[@name="opponent"]')->length === 1
            && $xpath->query($form . '//*[@data-booking-opponent][@hidden]//input[@name="opponent"][@disabled][@maxlength="120"][not(@required)]')->length === 1,
        "$role: Only one optional, initially hidden and disabled opponent field may be offered."
    );
    check(
        $xpath->query($form . '//*[@data-event-type-field and @data-event-type-field!="bus"]')->length === 1
            && $xpath->query($form . '//*[@data-event-type-field="match"]//*[@data-game-start-time]')->length === 1,
        "$role: Only the shared game-start field must depend on the match category."
    );
    check(
        $xpath->query($form . '//select[@name="event_type"]')->length === 1
            && $xpath->query($form . '//input[@name="event_type"]')->length === 0,
        "$role: The selected category must be submitted without a conflicting hidden input."
    );
    $categories = [];
    foreach ($xpath->query($form . '//select[@name="event_type"]/option[not(@hidden)]') as $option) {
        $categories[] = $option->getAttribute('value');
    }
    check(
        $categories === ($role === 'trainer' ? ['training', 'match', 'turnier'] : ['training', 'match', 'turnier', 'external']),
        "$role: Incorrect pitch booking categories."
    );
    check(
        $xpath->evaluate('string(' . $form . '//*[@id="event-title"]/@maxlength)') === '180',
        "$role: The title input must respect the database limit."
    );
    foreach (['destination', 'purpose', 'driver_name'] as $field) {
        check(
            $xpath->query($form . '//*[@name="' . $field . '"]')->length === 0,
            "$role: The removed vehicle field $field must not be submitted."
        );
    }
    check(
        $xpath->query($form . '//div[contains(concat(" ", normalize-space(@class), " "), " col-12 ")][.//textarea[@name="combined_title"]]')->length === 1,
        "$role: The note field must span the booking dialog."
    );
    checkDateTimeFields($xpath, $form);
    checkRequiredTitle($xpath, $form);
    if ($trainer) {
        check(
            $xpath->query('//*[@id="own-text-form"]//textarea[@name="combined_title"][@required]')->length === 1,
            'Trainers must still be able to edit a required note or vehicle purpose.'
        );
        check(
            $xpath->query('//*[@id="own-text-form"]//*[@name="team_id" or @name="team_name" or @name="opponent"]')->length === 0,
            'Trainers must not be able to change the team or opponent through text editing.'
        );
    }
    check(
        $xpath->query($form . '//*[@id="recurrence-fields"]/div[contains(@class, "row")][./div[1][contains(@class, "col-sm-4")]//*[@id="frequency"]][./div[2][@data-recurrence-interval][contains(@class, "col-sm-4")]//*[@id="interval"]][./div[3][@id="weekday-choices"][contains(@class, "col-sm-4")]//*[@id="recurrence-weekday"]]')->length === 1
            && $xpath->query($form . '//*[@data-recurrence-interval][@hidden]')->length === 1,
        "$role: Frequency, interval and weekday must share a row in that order, with the interval initially hidden."
    );
    check(
        $xpath->query($form . '//*[@data-recurrence-options]/div[contains(@class, "row")][./div[1][contains(@class, "col-sm-4")]//*[@id="limit-type"]][./div[2][contains(@class, "col-sm-4")]//*[@id="until"]][./div[3][contains(@class, "col-sm-4")]//*[@id="count"]][./div[4][contains(@class, "col-sm-4")]//*[@id="recurrence-last-date"][@readonly]]')->length === 1,
        "$role: The series end selector and its fields must share a separate row."
    );
    check(
        $xpath->query($form . '//input[@id="recurrence-weekday"][@readonly]')->length === 1
            && $xpath->query($form . '//*[@name="weekdays[]"]')->length === 0,
        "$role: The weekly weekday must be displayed read-only without weekday selection."
    );
    check(
        $xpath->query('//*[@id="booking-dialog"]//*[@data-booking-error][@aria-live]')->length === 1,
        "$role: Show booking feedback inside the booking dialog."
    );
    check($xpath->query('//*[@id="booking-form"]')->length === 1, 'Use exactly one create/edit booking form.');
    check($xpath->query('//*[@name="force_conflicts"]')->length === 0, 'Double bookings must not require an override checkbox.');
    check($xpath->query('//*[@id="edit-booking-dialog"]')->length === 0, 'Remove the separate edit dialog.');
    check(
        $xpath->query($form . '//input[@type="hidden" and @name="scope"]')->length === 1,
        'Keep the series editing scope.'
    );
    check($xpath->query($form . '//input[@name="occurrence_id"]')->length === 1, 'The shared form needs the edited ID.');
    check($xpath->query('//*[@id="calendar-date-picker"]')->length === 1, 'The calendar needs direct date selection.');
    check(
        $xpath->query('//*[@id="calendar-actions-menu"]//*[@id="calendar-resource-controls"]//input[@type="radio" and @data-calendar-resource="pitch"]')->length === 1
            && $xpath->query('//*[@id="calendar-actions-menu"]//*[@id="calendar-resource-controls"]//input[@type="radio" and @data-calendar-resource="bus"]')->length === 1
            && $xpath->query('//*[@id="calendar-actions-menu"]//*[@id="calendar-resource-controls"]//input[@type="radio" and @data-calendar-resource="cabin"]')->length === 1
            && $xpath->query('//*[@id="calendar-actions-menu"]//*[@id="calendar-resource-controls"]//input[@checked]')->length === 1
            && $xpath->query('//*[@id="calendar-resource-switcher"]')->length === 0,
        'Offer pitch, vehicle and cabin calendar choices inside the calendar menu.'
    );
    check($xpath->query('//*[@data-resource-type]')->length === 0, 'Replace the old calendar tabs.');
    check($xpath->query('//*[@id="booking-create-menu"]')->length === 1, "$role: Render exactly one booking menu.");
    $staff = in_array($role, ['admin', 'manager'], true);
    if ($staff) {
        check(
            $xpath->query('//*[@id="event-dialog"]//form[@action="/?action=booking-reject"][@data-confirm-action="reject"]')->length === 1,
            "$role: Confirm rejection from the event dialog."
        );
        check(
            $xpath->query('//*[@id="event-dialog"]//form[@data-cancel-form][@data-confirm-action="delete"]')->length === 1
                && $xpath->query('//*[@id="event-dialog"]//form[@data-cancel-cabin-form][@data-confirm-action="delete"]')->length === 1,
            "$role: Confirm deletion of bookings and cabin assignments."
        );
        check(
            $xpath->query('//*[@id="event-dialog"]//form[@data-cancel-form]//input[@name="spielplus_cancel" and @value="0"]')->length === 1,
            "$role: Send the optional SpielPlus cancellation choice with the delete action."
        );
    }
    check(
        $xpath->query('//*[@id="calendar-actions"]/*[@id="booking-create-menu"]')->length === 1
            && $xpath->query('//aside[@id="request-dashboard"]//*[@id="booking-create-menu"]')->length === 0
            && $xpath->query('//*[@id="booking-create-menu"]/summary[@aria-label="' . ($staff ? 'Buchung anlegen' : 'Buchungsanfrage stellen') . '"]/span[normalize-space()="+"]')->length === 1,
        "$role: Use one accessible plus menu in the calendar toolbar, including for trainers."
    );
    check(
        $xpath->query('//*[@id="booking-create-menu"]//*[@data-booking-option and @data-resource-mode="pitch"]')->length === 1
            && $xpath->query('//*[@id="booking-create-menu"]//*[@data-booking-option and @data-resource-mode="bus"]')->length === 1,
        "$role: Offer pitch and vehicle requests."
    );
    check(
        $xpath->query('//*[@id="booking-create-menu"]//*[@data-event-type="external"]')->length === 0,
        "$role: Do not offer external bookings in the creation menu."
    );
    check(
        $xpath->query('//*[@id="calendar-resource-controls"]//input[@type="radio" and @data-calendar-resource]')->length === 3
            && $xpath->query('//*[@id="calendar-resource-controls"]//input[@checked]')->length === 1,
        'Offer three calendar choices with one selected calendar.'
    );
    check(
        $xpath->query('//*[@data-calendar-view="cabin"]//*[@id="cabin-day"]')->length === 1
            && $xpath->query('//*[@data-calendar-view="cabin"]//*[@id="cabin-week"]')->length === 1
            && $xpath->query('//*[@data-calendar-legend="cabin"]')->length === 1
            && $xpath->query('//*[@data-resource-mode="cabin"]')->length === 0,
        'Cabins need a calendar but no independent booking option.'
    );
    foreach (['calendar-prev', 'calendar-next', 'calendar-today', 'calendar-date-picker'] as $control) {
        check($xpath->query('//div[contains(@class, "calendar-navigation")]/*[@id="' . $control . '"]')->length === 1, 'Group date navigation controls together.');
    }
    check(
        $xpath->query('//*[@id="calendar-date-picker"]//span[@class="calendar-date-reserve"][@aria-hidden="true"]')->length === 1
            && $xpath->query('//*[@id="calendar-date-picker"]//*[contains(text(), "⌄")]')->length === 0,
        'Reserve compact date-range width without a dropdown arrow or extra screen-reader text.'
    );
}

$request = [
    'assignment_id' => 42,
    'occurrence_id' => 9,
    'pending_assignment_ids' => '42,43',
    'assignment_status' => 'pending',
    'event_type' => 'training',
    'resource_type' => 'pitch',
    'resource_names' => 'Test pitch, Test pitch 2',
    'title' => 'Test title',
    'team_name' => null,
    'cabins' => null,
    'starts_at' => '2026-10-24 13:07:00',
    'ends_at' => '2026-10-24 15:03:00',
];
$seriesRequest = array_merge($request, [
    'group_id' => 5, 'is_series_summary' => 1, 'occurrence_count' => 3,
    'occurrence_ids' => '9,10,11',
]);
foreach (['trainer', 'manager'] as $role) {
    $seriesDocument = new DOMDocument();
    $seriesDocument->loadHTML(
        '<?xml encoding="UTF-8">' . Views::dashboard(['role' => $role], [$seriesRequest], 'test-csrf'),
        LIBXML_NOERROR | LIBXML_NOWARNING
    );
    $seriesXpath = new DOMXPath($seriesDocument);
    check($seriesXpath->query('//button[@data-request-series="true"]')->length === 1,
        "$role: The series editor must use the complete series.");
    check($seriesXpath->query('//form/input[@name="request_scope" and @value="series"]')->length === 1,
        "$role: The request action must target all open series assignments.");
    check(str_contains($seriesDocument->textContent, '3 Serientermine'),
        "$role: Series requests must display their occurrence count.");
}
$document = new DOMDocument();
$document->loadHTML(
    '<?xml encoding="UTF-8">' . Views::dashboard(['role' => 'trainer'], [$request], 'test-csrf'),
    LIBXML_NOERROR | LIBXML_NOWARNING
);
$xpath = new DOMXPath($document);
check(
    $xpath->query('//form[contains(@class, "request-edit-form")]')->length === 0,
    'Do not render a separate inline request-edit form.'
);
$editButton = $xpath->query('//button[@data-request-edit]');
check($editButton->length === 1, 'Offer request editing through a dialog trigger.');
check($editButton->item(0)->textContent === 'Ändern', 'The request action must be labelled Ändern.');
check($editButton->item(0)->getAttribute('data-occurrence-id') === '9', 'The request dialog must identify its occurrence.');
$jumpButton = $xpath->query('//button[@data-dashboard-jump][contains(@class, "request-calendar-jump")]');
check(
    $jumpButton->length === 1
        && $jumpButton->item(0)->getAttribute('data-occurrence-id') === '9',
    'Request calendar navigation must identify the complete occurrence.'
);
check(
    $xpath->query('//form[@action="/?action=booking-delete"][@data-confirm-action="delete"]//input[@name="assignment_ids[]"]')->length === 2,
    'Delete all pending place assignments together.'
);
check(
    $xpath->query('//form[@action="/?action=booking-delete"]//button[@type="submit"]')->item(0)->textContent === 'Löschen',
    'Label permanent request removal as Löschen.'
);
$allRequestsDocument = new DOMDocument();
$allRequestsDocument->loadHTML(
    '<?xml encoding="UTF-8">' . Views::dashboard(['role' => 'trainer'], [$request], 'test-csrf', '', true, true, 2, 21, 3, 10),
    LIBXML_NOERROR | LIBXML_NOWARNING
);
$allRequestsXPath = new DOMXPath($allRequestsDocument);
check(
    $allRequestsXPath->query('//a[contains(@href, "requests_page=1") and normalize-space(.)="Zurück"]')->length === 1,
    'Show pagination for request lists larger than one page.'
);
check(
    $allRequestsXPath->query('//a[contains(@href, "requests_page=3") and normalize-space(.)="Weiter"]')->length === 1,
    'Show the next ten-item request page.'
);
check(
    $allRequestsXPath->query('//a[contains(@href, "requests_page=4")]')->length === 0,
    'Do not render a page link beyond the last request page.'
);
$trainerCalendar = Views::calendar(['role' => 'trainer'], 'test-csrf', []);
check(str_contains($trainerCalendar, 'data-allow-cabins="false"'), 'Trainers must not be offered cabin choices.');
$staffCalendar = Views::calendar(['role' => 'manager'], 'test-csrf', []);
check(str_contains($staffCalendar, 'data-request-approve hidden'), 'The dialog must offer approval while reviewing a request.');
check(str_contains($staffCalendar, '>Freigeben</button>'), 'The request approval action must be labeled Freigeben.');
check(
    str_contains($staffCalendar, 'data-spielplus-confirm')
        && str_contains($staffCalendar, 'name="spielplus_create"')
        && str_contains($staffCalendar, 'name="official_referee"'),
    'Staff must be able to choose SpielPlus entry and referee assignment before saving a match.'
);

$staffDashboard = Views::dashboard(['role' => 'manager'], [$request], 'test-csrf');
$document->loadHTML('<?xml encoding="UTF-8">' . $staffDashboard, LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($document);
check(
    $xpath->query('//button[@data-request-approve][@data-occurrence-id="9"]')->length === 1,
    'Staff approval must open the request editor for the occurrence.'
);
check(
    $xpath->query('//form[@action="/?action=booking-reject"][@data-confirm-action="reject"]//input[@name="assignment_ids[]"]')->length === 2,
    'Reject all pending place assignments together.'
);

check(
    $xpath->query('//form[@action="/?action=booking-reject"][@data-confirm-action="reject"]')->length === 1,
    'Confirm rejection from the request dashboard.'
);

$changeRequest = [
    'id' => 17,
    'occurrence_id' => 10,
    'requester_id' => 1,
    'kind' => 'change',
    'scope' => 'one',
    'status' => 'pending',
    'version' => 'test-version',
    'title' => 'Test title',
    'team_name' => null,
    'requester_name' => 'Test trainer',
    'original' => ['starts_at' => '2026-10-24 13:07:00', 'ends_at' => '2026-10-24 15:03:00'],
    'original_type_name' => 'Training',
    'original_resource_names' => ['Test pitch'],
    'snapshot' => ['occurrences' => [['id' => 10]]],
    'payload' => [
        'starts_at' => '2026-10-25T14:15',
        'ends_at' => '2026-10-25T16:30',
        'event_type' => 'training',
        'frequency' => 'none',
    ],
    'proposed_type_name' => 'Training',
    'resource_names' => ['Test pitch'],
];
$changeDashboard = Views::dashboard(
    ['id' => 1, 'role' => 'trainer'],
    [$seriesRequest],
    'test-csrf',
    '',
    true,
    false,
    1,
    1,
    1,
    10,
    '/',
    [$changeRequest]
);
$document->loadHTML('<?xml encoding="UTF-8">' . $changeDashboard, LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($document);
$originalRequest = $xpath->query('//div[@id="request-list"]/article[@data-occurrence-ids="9,10,11"]');
check($originalRequest->length === 1, 'Keep the original booking request as the change request parent.');
check(
    $xpath->query('//div[@id="request-list"]/article[@data-occurrence-ids="9,10,11"]/following-sibling::article[1][contains(@class, "request-row-change")]')->length === 1,
    'Show a change request directly below its original booking request.'
);
check(
    str_contains($document->textContent, '25.10.2026 14:15')
        && str_contains($document->textContent, 'Gewünschtes Ende: 16:30')
        && !str_contains($document->textContent, '2026-10-25T14:15'),
    'Display the requested start and end without repeating the start.'
);
check(
    $xpath->query('//article[contains(@class, "request-row-change")]/button[@data-request-summary]/span[@role="img" and @aria-label="Offen"]')->length === 1
        && $xpath->query('//article[contains(@class, "request-row-change")]/div[contains(@class, "request-row-details")][not(@hidden)]//span[contains(@class, "request-details") and contains(normalize-space(), "Gewünschtes Ende:")]')->length === 1,
    'Show the change request status and its requested end without expansion.'
);
check(
    $xpath->query('//article[contains(@class, "request-row-change")]//form[@action="/?action=booking-change-delete"][@data-confirm-action="delete"]//button[normalize-space()="Löschen"]')->length === 1,
    'Allow trainers to delete their own open change requests.'
);
$changeJump = $xpath->query('//article[contains(@class, "request-row-change")]//button[@data-dashboard-jump][@data-change-proposal="true"][contains(@class, "request-calendar-jump")]');
check(
    $changeJump->length === 1
        && $changeJump->item(0)->getAttribute('data-occurrence-id') === '10'
        && $changeJump->item(0)->getAttribute('data-resource-type') === 'pitch'
        && str_starts_with($changeJump->item(0)->getAttribute('data-start'), '2026-10-25T14:15:00'),
    'Make change requests clickable to jump to the requested proposal in the correct calendar.'
);
$approvedChangeDashboard = Views::dashboard(
    ['id' => 1, 'role' => 'trainer'],
    [$seriesRequest],
    'test-csrf',
    '',
    true,
    true,
    1,
    1,
    1,
    10,
    '/',
    [array_replace($changeRequest, ['status' => 'approved'])]
);
$document->loadHTML('<?xml encoding="UTF-8">' . $approvedChangeDashboard, LIBXML_NOERROR | LIBXML_NOWARNING);
$approvedChangeJump = (new DOMXPath($document))->query(
    '//article[contains(@class, "request-row-change")]//button[@data-dashboard-jump][contains(@class, "request-calendar-jump")]'
);
check(
    $approvedChangeJump->length === 1
        && !$approvedChangeJump->item(0)->hasAttribute('data-change-proposal')
        && $approvedChangeJump->item(0)->getAttribute('data-resource-type') === 'pitch'
        && str_starts_with($approvedChangeJump->item(0)->getAttribute('data-start'), '2026-10-25T14:15:00'),
    'Clicking an approved change request must target the confirmed booking at its updated time.'
);

$publicCalendar = Views::calendar(null, 'test-csrf', []);
check(
    !str_contains($publicCalendar, 'id="booking-form"'),
    'Anonymous visitors must not be offered a booking form.'
);

foreach ([null, ['role' => 'trainer'], ['role' => 'manager'], ['role' => 'admin']] as $user) {
    $calendar = Views::calendar($user, 'test-csrf', []);
    check(
        !str_contains($calendar, 'mobile-calendar') && !str_contains($calendar, 'Handy-Ansicht'),
        'The separate mobile calendar must not be offered to any role.'
    );
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $calendar, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    check(
        !str_contains($calendar, 'Plätze mit ihren Kabinen und Fahrzeuge auf einen Blick.'),
        'The calendar must not display the removed description.'
    );
    check(
        $xpath->query('//*[@id="calendar-actions-menu"]/summary[@aria-label="Ansicht einstellen"]')->length === 1
            && $xpath->query('//*[@id="calendar-actions-menu"]//*[@data-calendar-actions-panel]')->length === 1
            && $xpath->query('//*[@id="calendar-resource-controls"]//input[@data-calendar-resource]')->length === ($user === null ? 2 : 3)
            && $xpath->query('//*[@id="calendar-resource-controls"]//input[@checked]')->length === 1
            && $xpath->query('//*[@id="calendar-actions-menu"]//*[@data-calendar-menu-option]')->length === ($user === null ? 4 : 5)
            && $xpath->query('//input[@name="calendar-view"][@type="radio"]')->length === 2
            && $xpath->query('//input[@name="calendar-view"][@checked]')->length === 1
            && $xpath->query('//*[@id="full-day-toggle"]')->length === 0
            && $xpath->query('//*[@id="calendar-view-controls"]//*[@data-view="day"]')->length === 1
            && $xpath->query('//*[@id="calendar-view-controls"]//*[@data-view="week"]')->length === 1
            && $xpath->query('//input[@data-view]')->length === 2,
        'Every role must have one set of calendar view controls in the menu.'
    );
    check(
        $xpath->query('//*[@data-calendar-resource="cabin" or @data-calendar-view="cabin" or @data-calendar-legend="cabin"]')->length
            === ($user === null ? 0 : 3),
        'The cabin calendar must be available only to logged-in users.'
    );
    check(
        $xpath->query('//*[@id="calendar-actions-menu"]//*[@data-booking-option]')->length === 0
            && $xpath->query('//*[@id="calendar-actions-menu"]//*[@id="full-day-toggle"]')->length === 0
            && $xpath->query('//*[@id="calendar-actions-menu"]//*[@id="calendar-view-controls"]')->length === 1,
        'The burger menu must contain only view settings on every screen size.'
    );
    check(
        $xpath->query('//*[@id="cabin-pdf-download"]')->length === 0,
        'The calendar menu must not offer a cabin PDF download.'
    );
    foreach (['resources', 'date', 'time', 'cabins', 'type', 'status', 'recurrence'] as $field) {
        check(
            $xpath->query('//*[@id="event-dialog"]//*[@data-event-' . $field . ']')->length === 1,
            "Event details must include $field."
        );
    }
    check(
        $xpath->query('//*[@id="event-dialog"]//*[@data-game-start-time-field][@hidden]')->length === 1
            && $xpath->query('//*[@id="event-dialog"]//*[@data-game-start-time-display][@hidden]')->length === 1
            && $xpath->query('//*[@id="event-dialog"]//dt[normalize-space()="Anstoß"]')->length === 1,
        'The event details dialog must include a conditionally visible kickoff time.'
    );
    check(
        $xpath->query('//*[@id="event-dialog"]//*[@data-event-resource]')->length === 0
            && $xpath->query('//*[@id="event-dialog"]//dt[normalize-space()="Plätze"]/following-sibling::dd[1][@data-event-resources]')->length === 1,
        'Show booked places once under the renamed label, without a separate resource field.'
    );
    $staff = in_array($user['role'] ?? '', ['admin', 'manager'], true);
    foreach (['destination', 'purpose', 'driver'] as $field) {
        check(
            $xpath->query('//*[@id="event-dialog"]//*[@data-event-' . $field . ']')->length === 0,
            "Removed event field $field must not appear in the detail dialog."
        );
    }
    foreach (['notes'] as $field) {
        check(
            $xpath->query('//*[@id="event-dialog"]//*[@data-event-' . $field . ']')->length === ($user !== null ? 1 : 0),
            "Only authenticated users may see the private event field $field."
        );
    }
}

$service = (new ReflectionClass(BookingService::class))->newInstanceWithoutConstructor();
$layoutDocument = new DOMDocument();
$layoutDocument->loadHTML(
    '<?xml encoding="UTF-8">' . Views::layout('Test', '', null, 'test-csrf', 'https://example.test'),
    LIBXML_NOERROR | LIBXML_NOWARNING
);
$layoutXPath = new DOMXPath($layoutDocument);
check(
    $layoutXPath->query('//dialog[@id="action-confirm-dialog"]//*[@data-confirm-submit]')->length === 1,
    'Render the shared confirmation dialog on every page.'
);
check(
    $layoutXPath->query('//dialog[@id="action-confirm-dialog"]//*[@data-spielplus-cancel-wrap]//*[@data-spielplus-cancel-checkbox]')->length === 1,
    'Offer an optional SpielPlus cancellation in the shared delete confirmation.'
);
foreach ([null, 'trainer', 'manager', 'admin'] as $role) {
    $user = $role === null ? null : [
        'role' => $role, 'name' => 'Test User',
    ];
    $accountDocument = new DOMDocument();
    $accountDocument->loadHTML(
        '<?xml encoding="UTF-8">' . Views::layout('Test', '', $user, 'test-csrf', 'https://example.test'),
        LIBXML_NOERROR | LIBXML_NOWARNING
    );
    $accountXPath = new DOMXPath($accountDocument);
    check(
        $accountXPath->query('//nav//a[@href="/?page=functional-settings&group=booking"]')->length === ($role === 'admin' ? 1 : 0),
        'Only admins may see the settings link.'
    );
    check(
        $accountXPath->query('//nav//details[@id="settings-menu"]//button[@data-delete-period-open]')->length === (in_array($role, ['admin', 'manager'], true) ? 1 : 0)
            && $accountXPath->query('//dialog[@id="delete-period-dialog"]//form[@id="delete-period-form"]')->length === (in_array($role, ['admin', 'manager'], true) ? 1 : 0),
        'Admins and managers may access the permitted period deletion options from the settings menu.'
    );
    if ($role === 'manager') {
        check(
            $accountXPath->query('//dialog[@id="delete-period-dialog"]//*[@name="all_dates" and @type="radio"]')->length === 2
                && $accountXPath->query('//dialog[@id="delete-period-dialog"]//*[@name="selection"]/option')->length === 3
                && $accountXPath->query('//dialog[@id="delete-period-dialog"]//*[@name="selection"]/option[@value="all" or @value="manual" or @value="spielplus"]')->length === 3
                && $accountXPath->query('//dialog[@id="delete-period-dialog"]//*[@data-delete-period-range]//*[@name="from"]')->length === 1
                && $accountXPath->query('//dialog[@id="delete-period-dialog"]//*[@id="delete-period-selection"]/following::input[@id="delete-period-all-dates"]')->length === 1
                && $accountXPath->query('//dialog[@id="delete-period-dialog"]//*[@id="delete-period-all-dates"]/following::input[@id="delete-period-date-range"]')->length === 1
                && $accountXPath->query('//dialog[@id="delete-period-dialog"]//*[@id="delete-period-date-range"]/following::*[@data-delete-period-range]')->length === 1,
            'Managers may select every booking type and choose all matching dates or a date range.'
        );
    }
    if ($role === null) {
        check(
            $accountXPath->query('//nav//*[@id="user-menu"]')->length === 0
                && $accountXPath->query('//nav//a[@href="/?page=login"]')->length === 1
                && $accountXPath->query('//nav//form')->length === 0,
            'Guests must only see sign-in, not account actions.'
        );
        continue;
    }
    $accountMenu = '//nav//details[@id="user-menu"]';
    check(
        $accountXPath->query($accountMenu . '/summary[@aria-label="Benutzermenü"]//*[local-name()="svg"]')->length === 1
            && $accountXPath->query($accountMenu . '/preceding-sibling::span[@class="user-account-name" and normalize-space()="Test User"]')->length === 1
            && $accountXPath->query($accountMenu . '/summary//*[contains(@class, "user-account-name")]')->length === 0
            && $accountXPath->query($accountMenu . '//button[@data-own-profile]')->length === 1
            && $accountXPath->query($accountMenu . '//button[@data-own-password]')->length === 1
            && $accountXPath->query($accountMenu . '//a')->length === 0
            && $accountXPath->query($accountMenu . '//button')->length === 3
            && $accountXPath->query($accountMenu . '//form[@action="/?action=logout"][@method="post"]//input[@name="_csrf"][@value="test-csrf"]')->length === 1
            && $accountXPath->query('//nav//details[@id="user-menu"][@open]')->length === 0
            && $accountXPath->query('//nav//a[@href="/?page=login"]')->length === 0,
        "$role: Account actions must be inside a closed icon-and-name menu with protected logout."
    );
    foreach (['resources&category=pitch', 'resources&category=bus', 'resources&category=cabin', 'users', 'booking-types'] as $page) {
        check(
            $accountXPath->query('//nav//details[@id="settings-menu"]//a[@href="/?page=' . $page . '"]')->length === ($role === 'admin' ? 1 : 0)
                && $accountXPath->query($accountMenu . '//a[@href="/?page=' . $page . '"]')->length === 0,
            "$role: Only admins may see $page in the settings menu."
        );
    }
    foreach (['registrations', 'teams', 'spielplus'] as $page) {
        check(
            $accountXPath->query('//nav//details[@id="settings-menu"]//a[@href="/?page=' . $page . '"]')->length
                === (in_array($role, ['admin', 'manager'], true) ? 1 : 0),
            "$role: Staff must see $page in the settings menu."
        );
    }
    check(
        $accountXPath->query('//nav//details[@id="settings-menu"]/summary[@aria-label="Einstellungen"]//*[local-name()="svg"]')->length === (in_array($role, ['admin', 'manager'], true) ? 1 : 0)
            && $accountXPath->query('//nav//details[@id="user-menu"]/following-sibling::details[@id="settings-menu" and not(following-sibling::*)]')->length === (in_array($role, ['admin', 'manager'], true) ? 1 : 0)
            && $accountXPath->query('//nav//details[@id="settings-menu"]//section[h2]')->length === (in_array($role, ['admin', 'manager'], true) ? 3 : 0)
            && $accountXPath->query('//nav//details[@id="settings-menu"]//section[@aria-label="Einstellungen" and a[@href="/?page=functional-settings&group=booking"]]')->length === ($role === 'admin' ? 1 : 0),
        "$role: Settings must be grouped and visible to staff only."
    );
}
$profileDocument = new DOMDocument();
$profileDocument->loadHTML(
    '<?xml encoding="UTF-8">' . Views::profile([
        'name' => 'Test User',
        'username' => 'test.user',
        'email' => null,
    ], 'test-csrf'),
    LIBXML_NOERROR | LIBXML_NOWARNING
);
$profileXPath = new DOMXPath($profileDocument);
check(
    $profileXPath->query('//dialog[@id="own-profile-dialog"]//form[@action="/?action=profile-update"]//button[@data-dialog-close and normalize-space()="Abbrechen"]')->length === 1
        && $profileXPath->query('//form[@action="/?action=profile-update"]//button[@type="submit" and normalize-space()="Speichern"]')->length === 1,
    'The profile must offer cancellation without submitting changes and retain its save button.'
);
$profileFieldIds = [];
foreach ($profileXPath->query('//form[@action="/?action=profile-update"]//div/input[@id]') as $input) {
    $profileFieldIds[] = $input->getAttribute('id');
}
check(
    $profileXPath->query('//form[@action="/?action=profile-update"]//input[@name="name"]')->length === 1
        && $profileXPath->query('//form[@action="/?action=profile-update"]//input[@name="username"]')->length === 0
        && $profileXPath->query('//form[@action="/?action=profile-update"]//input[@readonly and @tabindex="-1" and @value="test.user"]')->length === 1
        && $profileFieldIds === ['profile-username', 'profile-name', 'profile-email', 'profile-booking-notifications'],
    'The profile must put the read-only, keyboard-skipped username first, followed by editable fields.'
);
$setupHtml = Views::setup('test-csrf');
check(
    str_contains($setupHtml, 'name="name"')
        && !str_contains($setupHtml, 'name="first_name"')
        && !str_contains($setupHtml, 'name="last_name"'),
    'The initial admin setup must collect a single name.'
);
$bookingTypesHtml = Views::bookingTypes(BookingTypeService::defaults(), 'test-csrf');
$bookingTypesDocument = new DOMDocument();
$bookingTypesDocument->loadHTML(
    '<!doctype html><html><body>' . $bookingTypesHtml . '</body></html>',
    LIBXML_NOERROR | LIBXML_NOWARNING
);
$bookingTypesXPath = new DOMXPath($bookingTypesDocument);
$bookingTypePalette = array_values(BookingTypeService::palette());
$bookingTypePaletteRows = array_chunk($bookingTypePalette, 10);
$bookingTypePaletteOrderingIsValid = count($bookingTypePaletteRows) === 4;
$previousPaletteLuminances = array_fill(0, 10, -1.0);
foreach ($bookingTypePaletteRows as $paletteRow) {
    $previousHue = -1.0;
    foreach ($paletteRow as $column => $paletteColor) {
        $hue = colorHue($paletteColor['hex']);
        if ($column < 9 && $hue < $previousHue) {
            $bookingTypePaletteOrderingIsValid = false;
        }
        if ($column < 9) {
            $previousHue = $hue;
        }
        $luminance = colorLuminance($paletteColor['hex']);
        if ($luminance <= $previousPaletteLuminances[$column]) {
            $bookingTypePaletteOrderingIsValid = false;
        }
        $previousPaletteLuminances[$column] = $luminance;
    }
}
$bookingTypeForms = $bookingTypesXPath->query('//form[@action="/?action=booking-type-save"]');
$bookingTypeColorPickers = $bookingTypesXPath->query('//div[@data-booking-color-picker]');
$bookingTypeColorOptions = $bookingTypesXPath->query('//button[@data-booking-color-option]');
$bookingTypeRows = $bookingTypesXPath->query('//table[contains(@class, "booking-type-table")]/tbody/tr');
$bookingTypeColorOptionLabelsAreHidden = true;
foreach ($bookingTypeColorOptions as $colorOption) {
    if (trim($colorOption->textContent) !== '') {
        $bookingTypeColorOptionLabelsAreHidden = false;
        break;
    }
}
check(
    count(BookingTypeService::palette()) === 40
        && $bookingTypePaletteOrderingIsValid
        && isset(
            BookingTypeService::palette()['black-dark'],
            BookingTypeService::palette()['yellow-light'],
            BookingTypeService::palette()['orange-light'],
            BookingTypeService::palette()['green-light'],
            BookingTypeService::palette()['blue-light']
        )
        && BookingTypeService::palette()['yellow-light']['text_hex'] === '#000000'
        && BookingTypeService::palette()['black-dark']['text_hex'] === '#ffffff'
        && $bookingTypeForms->length === 2
        && $bookingTypeRows->length === count(BookingTypeService::defaults())
        && $bookingTypeColorPickers->length === 2
        && $bookingTypeColorOptions->length
            === count(BookingTypeService::palette()) * $bookingTypeForms->length
        && $bookingTypeColorOptionLabelsAreHidden
        && $bookingTypesXPath->query('//table[contains(@class, "booking-type-table")]//input[@name="name" or @name="color"]')->length === 0
        && $bookingTypesXPath->query('//table[contains(@class, "booking-type-table")]//button[@data-booking-type-edit]')->length
            === count(BookingTypeService::defaults())
        && $bookingTypesXPath->query('//dialog[@id="booking-type-edit-dialog"]//input[@name="name"]')->length === 1
        && $bookingTypesXPath->query('//dialog[@id="booking-type-edit-dialog"]//input[@type="checkbox" and @name="trainer_requestable"]')->length === 1
        && $bookingTypesXPath->query('//form[@id="booking-type-create-form"]//input[@type="checkbox" and @name="trainer_requestable" and @checked]')->length === 1
        && $bookingTypesXPath->query('//table[contains(@class, "booking-type-table")]//td[@data-trainer-requestable]')->length
            === count(BookingTypeService::defaults())
        && $bookingTypesXPath->query('//table[contains(@class, "booking-type-table")]//button[@data-booking-type-edit and @data-booking-type-trainer-requestable]')->length
            === count(BookingTypeService::defaults())
        && $bookingTypesXPath->query('//form[@action="/?action=booking-type-status"]')->length
            === count(BookingTypeService::defaults())
        && $bookingTypesXPath->query('//form[@action="/?action=booking-type-remove" and @data-confirm-action="delete"]')->length
            === count(BookingTypeService::defaults()),
    'The booking-type admin page must render read-only rows and a dialog editor with an expanded text-free palette.'
);
$emptyDatabaseSetupHtml = Views::setup('test-csrf', '', [
    'existing_table_count' => 0,
    'table_count' => 12,
]);
check(
    str_contains($emptyDatabaseSetupHtml, 'name="schema_action" value="keep"')
        && !str_contains($emptyDatabaseSetupHtml, 'id="setup-recreate"')
        && str_contains($emptyDatabaseSetupHtml, 'Datenbankschema und die Standardressourcen angelegt'),
    'An empty database must be prepared by the web setup without offering a destructive reset.'
);
$trainerBookingTypes = array_map(static function (array $type): array {
    $type['trainer_requestable'] = in_array($type['code'], ['match', 'external'], true);
    return $type;
}, BookingTypeService::defaults());
$trainerCalendar = Views::calendar(
    ['role' => 'trainer'],
    'test-csrf',
    [],
    bookingTypes: $trainerBookingTypes
);
$trainerCalendarDocument = new DOMDocument();
$trainerCalendarDocument->loadHTML(
    '<?xml encoding="UTF-8">' . $trainerCalendar,
    LIBXML_NOERROR | LIBXML_NOWARNING
);
$trainerCalendarXPath = new DOMXPath($trainerCalendarDocument);
$trainerCategoryOptions = [];
foreach ($trainerCalendarXPath->query('//*[@id="booking-form"]//select[@name="event_type"]/option[not(@hidden)]') as $option) {
    $trainerCategoryOptions[] = $option->getAttribute('value');
}
check(
    $trainerCategoryOptions === ['match', 'external'],
    'Trainer categories must follow each booking type setting, including external bookings.'
);
$existingDatabaseSetupHtml = Views::setup('test-csrf', '', [
    'existing_table_count' => 5,
    'table_count' => 12,
]);
check(
    str_contains($existingDatabaseSetupHtml, 'id="setup-keep"')
        && str_contains($existingDatabaseSetupHtml, 'id="setup-recreate"')
        && str_contains($existingDatabaseSetupHtml, 'name="confirm_recreate"')
        && str_contains($existingDatabaseSetupHtml, 'unwiderruflich gelöscht'),
    'Existing application tables must offer preservation or an explicitly confirmed recreation.'
);
$schemaRepairHtml = Views::setup('test-csrf', '', [
    'existing_table_count' => 5,
    'table_count' => 12,
], false);
check(
    str_contains($schemaRepairHtml, 'Datenbankschema vervollständigen')
        && str_contains($schemaRepairHtml, 'name="schema_action" value="keep"')
        && !str_contains($schemaRepairHtml, 'id="setup-recreate"')
        && !str_contains($schemaRepairHtml, 'name="email"'),
    'An existing admin must only be offered a non-destructive schema repair.'
);
$inviteHtml = Views::users([], 'test-csrf', 1, '', 'invite');
$createHtml = Views::users([], 'test-csrf', 1, '', 'create');
check(
    str_contains($inviteHtml, 'name="name"')
        && str_contains($createHtml, 'name="name"')
        && !str_contains($inviteHtml, 'name="last_name"')
        && !str_contains($createHtml, 'name="last_name"'),
    'Admin user forms must collect a single name.'
);
$validateDetails = new ReflectionMethod(BookingService::class, 'validateEventDetails');
$slot = [new DateTimeImmutable('2038-01-10 10:00'), new DateTimeImmutable('2038-01-10 11:30')];
foreach (['training', 'match', 'external', 'bus'] as $eventType) {
    $isBus = $eventType === 'bus';
    $input = $eventType === 'match' ? ['game_start_time' => '10:30'] : [];
    foreach ([null, '', " \t\n", "\u{00A0}\u{2003}"] as $title) {
        try {
            $validateDetails->invoke($service, $input + ['title' => $title, 'purpose' => 'Vehicle purpose'], $eventType, ...$slot);
        } catch (RuntimeException $exception) {
            check(
                $exception->getMessage() === ($isBus
                    ? 'Bitte gib einen Fahrtzweck an.'
                    : 'Bitte gib eine Mannschaft oder einen Hinweis an.'),
                "$eventType: Missing titles must report the required-field error."
            );
            continue;
        }
        throw new RuntimeException("$eventType: The server accepted an empty title.");
    }
    foreach (['  Test team  ' => 'Test team', str_repeat('ä', 180) => str_repeat('ä', 180)] as $title => $expected) {
        $details = $validateDetails->invoke($service, $input + ['title' => $title], $eventType, ...$slot);
        check($details['title'] === $expected, "$eventType: Valid titles must be retained and trimmed.");
    }
    try {
        $validateDetails->invoke($service, $input + ['title' => str_repeat('ä', 181)], $eventType, ...$slot);
    } catch (RuntimeException $exception) {
        check(
            $exception->getMessage() === ($isBus ? 'Fahrtzweck' : 'Hinweis') . ' darf höchstens 180 Zeichen lang sein.',
            "$eventType: Enforce the existing 180-character title limit."
        );
        continue;
    }
    throw new RuntimeException("$eventType: The server accepted an overlong title.");
}

$buttonPages = [
    Views::calendar(['role' => 'admin'], 'test-csrf', []),
    Views::bookingMails([], ['items' => [], 'page' => 1, 'page_count' => 1], 1, 1, 'test-csrf'),
    Views::users([], 'test-csrf', 1),
    Views::users([], 'test-csrf', 1, '', 'invite'),
    Views::users([], 'test-csrf', 1, '', 'create'),
    Views::resources([], [], 'test-csrf'),
    Views::resources([], [], 'test-csrf', '', 'create'),
    Views::bookingTypes(BookingTypeService::defaults(), 'test-csrf'),
    Views::setup('test-csrf'),
    Views::invite('token', 'test-csrf'),
    Views::forgot('test-csrf'),
    Views::reset('token', 'test-csrf'),
];
foreach ($buttonPages as $html) {
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    foreach ($xpath->query('//button[@type="submit"]') as $button) {
        $label = trim($button->textContent);
        // The queued-mail count and object distinguish this from the request decisions beside it.
        if ($xpath->query('ancestor::form[@action="/?action=booking-notifications-send"]', $button)->length === 1) {
            check(preg_match('/\AMails versenden \(\d+\)\z/', $label) === 1, "Unexpected mail button label: $label");
            continue;
        }
        check(
            preg_match('/\s/u', $label) !== 1,
            "Submit buttons must use one word unless needed to distinguish actions: $label"
        );
    }
}

echo "Booking dialog checks passed.\n";
