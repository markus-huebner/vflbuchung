<?php
declare(strict_types=1);

use App\CabinCalendarPdf;

require getcwd() . '/www/vendor/autoload.php';

function checkPdf(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function pageCount(string $pdf): int
{
    checkPdf(str_starts_with($pdf, '%PDF-1.4'), 'Expected a PDF document.');
    $info = inspectPdf($pdf, ['pdfinfo']);
    checkPdf(preg_match('/^Pages:\s+(\d+)/m', $info, $match) === 1, 'Expected a PDF page tree.');
    checkPdf((bool) preg_match('/^Page size:\s+595\.\d+ x 841\.\d+ pts \(A4\)/m', $info), 'Every page must be A4.');
    return (int) $match[1];
}

function inspectPdf(string $pdf, array $command, array $afterFile = []): string
{
    $file = tempnam(sys_get_temp_dir(), 'cabin-pdf-');
    if ($file === false || file_put_contents($file, $pdf) === false) {
        throw new RuntimeException('Cannot write temporary PDF for inspection.');
    }
    try {
        $process = proc_open([...$command, $file, ...$afterFile], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start PDF inspection tool.');
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $status = proc_close($process);
        checkPdf($status === 0 && is_string($output), 'PDF inspection failed: ' . $error);
        return $output;
    } finally {
        unlink($file);
    }
}

function eventFor(int $hour, string $cabin = 'Kabine 1', string $date = '2041-01-03'): array
{
    return [
        'start' => sprintf('%sT%02d:00:00+01:00', $date, $hour),
        'end' => sprintf('%sT%02d:45:00+01:00', $date, $hour),
        'resource_name' => $cabin,
        'title' => 'VfL Kaufering', 'team_name' => 'U13', 'cabin_label' => 'Gast',
        'event_type' => 'match', 'event_type_name' => 'Spiel',
    ];
}

function pdfImage(string $pdf): GdImage
{
    $png = inspectPdf($pdf, ['pdftoppm', '-f', '1', '-l', '1', '-singlefile',
        '-scale-to-x', '1654', '-scale-to-y', '2339', '-png']);
    $image = imagecreatefromstring($png);
    checkPdf($image instanceof GdImage, 'The PDF page image must be readable.');
    return $image;
}

function darkBounds(GdImage $image, int $left, int $top, int $right, int $bottom): ?array
{
    $bounds = [$right + 1, $bottom + 1, -1, -1];
    for ($y = $top; $y <= $bottom; $y++) {
        for ($x = $left; $x <= $right; $x++) {
            $pixel = imagecolorsforindex($image, imagecolorat($image, $x, $y));
            if ($pixel['red'] < 100 && $pixel['green'] < 100 && $pixel['blue'] < 100) {
                $bounds = [min($bounds[0], $x), min($bounds[1], $y), max($bounds[2], $x), max($bounds[3], $y)];
            }
        }
    }
    return $bounds[2] < 0 ? null : $bounds;
}

function checkTournamentHeader(GdImage $image): void
{
    $logo = darkBounds($image, 100, 65, 540, 205);
    $title = darkBounds($image, 900, 65, 1554, 205);
    checkPdf($logo !== null && $logo[0] < 200, 'The tournament logo must be on the left.');
    checkPdf($title !== null && $title[2] >= 1540 && $title[2] <= 1555,
        'The tournament title must be aligned with the right margin.');
    checkPdf($logo[1] <= $title[3] && $title[1] <= $logo[3], 'The logo and title must share the same row.');
    $red = imagecolorsforindex($image, imagecolorat($image, 200, 213));
    checkPdf($red['red'] > 150 && $red['green'] < 100 && $red['blue'] < 100,
        'The red header line must remain visible.');
}

$start = new DateTimeImmutable('2041-01-03T00:00:00+01:00');
$end = new DateTimeImmutable('2041-01-04T00:00:00+01:00');
$class = new ReflectionClass(CabinCalendarPdf::class);
foreach (['FONT_PATH' => 'DejaVuSans.ttf', 'BOLD_FONT_PATH' => 'DejaVuSans-Bold.ttf'] as $constant => $file) {
    $font = $class->getConstant($constant);
    checkPdf(realpath($font) === realpath(getcwd() . '/www/htdocs/assets/fonts/' . $file) && is_readable($font),
        'The PDF font must be readable from the project directory: ' . $file);
}
$four = array_map(static fn(int $hour): array => eventFor($hour), [8, 9, 10, 11]);
$emptyPdf = CabinCalendarPdf::render([], 'tournament', $start, $end);
checkPdf(pageCount($emptyPdf) === 1, 'An empty export needs one explanatory page.');
$emptyImage = pdfImage($emptyPdf);
checkTournamentHeader($emptyImage);
imagedestroy($emptyImage);
$tournamentPdf = CabinCalendarPdf::render($four, 'tournament', $start, $end);
checkPdf(pageCount($tournamentPdf) === 1, 'Four normal bookings must fit one A4 page.');
$fontInfo = inspectPdf($tournamentPdf, ['pdffonts']);
checkPdf((bool) preg_match('/DejaVuSans\s+.*\s+yes\s+yes\s+yes\s/m', $fontInfo),
    'Regular DejaVu Sans must be embedded with a Unicode map.');
checkPdf((bool) preg_match('/DejaVuSans-Bold\s+.*\s+yes\s+yes\s+yes\s/m', $fontInfo),
    'Bold DejaVu Sans must be embedded with a Unicode map.');
$tournamentText = inspectPdf($tournamentPdf, ['pdftotext', '-layout'], ['-']);
checkPdf(str_contains($tournamentText, 'KABINE 1') && str_contains($tournamentText, 'U13')
    && str_contains($tournamentText, 'VFL KAUFERING') && str_contains($tournamentText, '08:00 - 08:45 UHR'),
    'Tournament bookings must contain selectable, searchable text.');
checkPdf(pageCount(CabinCalendarPdf::render([...$four, eventFor(12)], 'tournament', $start, $end)) === 2,
    'Five bookings must use a continuation page.');
checkPdf(pageCount(CabinCalendarPdf::render([...$four, eventFor(8, 'Kabine 2')], 'tournament', $start, $end)) === 2,
    'Each occupied cabin needs its own page.');
$standardPdf = CabinCalendarPdf::render($four);
checkPdf(pageCount($standardPdf) === 1, 'The default standard export must remain available.');
$standardText = inspectPdf($standardPdf, ['pdftotext', '-layout'], ['-']);
checkPdf(str_contains($standardText, 'Kabine 1') && str_contains($standardText, 'VfL Kaufering')
    && str_contains($standardText, '08:00 - 08:45'), 'Standard bookings must contain selectable text.');
$unicodeEvent = eventFor(8, 'Kabine Süd');
$unicodeEvent['title'] = 'München & Gäste – Übung';
$unicodeEvent['cabin_label'] = 'Schiedsrichter';
foreach (['standard', 'tournament'] as $format) {
    $pdf = CabinCalendarPdf::render([$unicodeEvent], $format, $start, $end);
    $text = inspectPdf($pdf, ['pdftotext', '-layout'], ['-']);
    $text = mb_strtoupper($text, 'UTF-8');
    checkPdf(str_contains($text, 'KABINE SÜD') && str_contains($text, 'MÜNCHEN')
        && str_contains($text, 'GÄSTE') && str_contains($text, 'ÜBUNG')
        && str_contains($text, 'SCHIEDSRICHTER'), 'Unicode text must be correctly extractable in both formats.');
}
$labeledEvent = eventFor(8);
$labeledEvent['team_name'] = '';
$literalEvent = $labeledEvent;
$literalEvent['title'] .= ' - ' . $literalEvent['cabin_label'];
$literalEvent['cabin_label'] = '';
checkPdf(inspectPdf(CabinCalendarPdf::render([$labeledEvent]), ['pdftotext', '-layout'], ['-'])
    === inspectPdf(CabinCalendarPdf::render([$literalEvent]), ['pdftotext', '-layout'], ['-']),
    'The standard PDF must display a simple hyphen between the booking title and cabin text.');
$standardImage = pdfImage($standardPdf);
$standardDate = imagecolorsforindex($standardImage, imagecolorat($standardImage, 200, 270));
$standardAccent = imagecolorsforindex($standardImage, imagecolorat($standardImage, 102, 270));
checkPdf($standardDate['red'] >= 240 && $standardDate['red'] < 250
    && $standardAccent['red'] > 150 && $standardAccent['green'] < 100,
    'The standard date heading must retain its shaded background and red accent.');
imagedestroy($standardImage);
$image = pdfImage($tournamentPdf);
checkTournamentHeader($image);
foreach ([102, 200, 1450] as $x) {
    $background = imagecolorsforindex($image, imagecolorat($image, $x, 320));
    checkPdf($background['red'] >= 252 && $background['green'] >= 252 && $background['blue'] >= 252,
        'The tournament date must have no colored background or accent.');
}
$dateBounds = darkBounds($image, 100, 300, 1554, 358);
checkPdf($dateBounds !== null && abs(($dateBounds[0] + $dateBounds[2]) / 2 - 827) < 12,
    'The tournament date must remain centered.');

$group = new ReflectionMethod(CabinCalendarPdf::class, 'groupTournamentEvents');
$groups = $group->invoke(null, $four, $start, $end);
$header = (new ReflectionMethod(CabinCalendarPdf::class, 'tournamentHeaderLayout'))->invoke(null, 'Kabine 1');
$layoutMethod = new ReflectionMethod(CabinCalendarPdf::class, 'tournamentBookingLayout');
$layout = $layoutMethod->invoke(null, $groups['2041-01-03']['cabins']['Kabine 1'], 2239 - $header['bottom']);
checkPdf($class->getConstant('TOURNAMENT_MIN_FONT_SIZE') / $class->getConstant('FONT_SCALE') >= 19,
    'The minimum tournament font must be at least 19 points on A4.');
checkPdf($layout !== null && count($layout['rows']) === 4 && $layout['font_size'] >= 40, 'Four rows need a readable minimum font size.');
checkPdf($header['lines'] === ['KABINE 1'], 'The cabin heading must be uppercase.');
checkPdf($layout['rows'][0]['title_lines'] === ['U13 – VFL KAUFERING']
    && $layout['rows'][0]['time'] === '08:00 - 08:45 UHR'
    && $layout['rows'][0]['label_lines'] === ['GAST'],
    'The title, time and cabin text must be retained for their separate lines.');
checkPdf($layout['time_font_size'] <= $layout['font_size'] * 0.62,
    'The time must be substantially smaller than the title and cabin text.');
checkPdf($layout['used_height'] <= 2239 - $header['bottom'], 'The rows must fit within the page margins.');
$wrap = new ReflectionMethod(CabinCalendarPdf::class, 'wrapText');
$textWidth = new ReflectionMethod(CabinCalendarPdf::class, 'textWidth');
$boldFont = $class->getConstant('BOLD_FONT_PATH');
$extra = (2239 - $header['bottom'] - $layout['used_height']) / count($layout['rows']);
$y = (float) $header['bottom'];
foreach ($layout['rows'] as $row) {
    $pixel = imagecolorsforindex($image, imagecolorat($image, 120, (int) round($y)));
    checkPdf($pixel['red'] > 235 && $pixel['green'] > 235 && $pixel['blue'] > 235,
        'Tournament rows must not have separator lines.');
    $y += $row['height'] + $extra;
}
$firstBaseline = $header['bottom'] + $extra / 4 + 15 + $layout['line_height'] * 0.8;
checkPdf($firstBaseline < $header['bottom'] + $extra / 2 + 15 + $layout['line_height'] * 0.8,
    'The first tournament entry must start higher than with centered row spacing.');
$timeBaseline = $firstBaseline + (count($layout['rows'][0]['title_lines']) - 0.8) * $layout['line_height']
    + $layout['time_line_height'] * 0.8;
$labelBaseline = $timeBaseline + $layout['time_line_height'] * 0.2 + $layout['line_height'] * 0.8;
foreach ([[$firstBaseline, $layout['font_size']], [$timeBaseline, $layout['time_font_size']],
    [$labelBaseline, $layout['font_size']]] as [$baseline, $fontSize]) {
    $left = 1654;
    $right = -1;
    for ($y = (int) floor($baseline - $fontSize * 1.5); $y <= (int) ceil($baseline + $fontSize * 0.15); $y++) {
        for ($x = 100; $x < 1554; $x++) {
            $pixel = imagecolorsforindex($image, imagecolorat($image, $x, $y));
            if ($pixel['red'] < 100 && $pixel['green'] < 100 && $pixel['blue'] < 100) {
                $left = min($left, $x);
                $right = max($right, $x);
            }
        }
    }
    checkPdf($right >= $left && abs(($left + $right) / 2 - 827) < 12,
        'Each booking line must be horizontally centered.');
}
imagedestroy($image);
$emptyLines = $wrap->invoke(null, 'KEINE KABINENBELEGUNGEN IM GEWÄHLTEN ZEITRAUM.', 1454, 40, $boldFont);
foreach ($emptyLines as $line) {
    checkPdf($textWidth->invoke(null, $line, 40, $boldFont) <= 1454, 'Empty-state text must fit within the A4 margins.');
}

$overnight = eventFor(23);
$overnight['start'] = '2041-01-03T23:30:00+01:00';
$overnight['end'] = '2041-01-04T00:30:00+01:00';
$twoDays = new DateTimeImmutable('2041-01-05T00:00:00+01:00');
$groups = $group->invoke(null, [$overnight], $start, $twoDays);
checkPdf(array_keys($groups) === ['2041-01-03', '2041-01-04'], 'A cross-midnight booking must appear on both days.');
checkPdf(pageCount(CabinCalendarPdf::render([$overnight], 'tournament', $start, $twoDays)) === 2,
    'Cross-midnight bookings need one page per affected day.');
checkPdf(pageCount(CabinCalendarPdf::render([$overnight], 'tournament', $end, $twoDays)) === 1,
    'Only dates in the selected range should be printed.');

$long = eventFor(8);
$long['title'] = str_repeat('Mannschaft ', 16);
$long['cabin_label'] = str_repeat('Gastverein ', 42);
$longBookings = array_map(static function (int $hour) use ($long): array {
    return array_replace($long, [
        'start' => sprintf('2041-01-03T%02d:00:00+01:00', $hour),
        'end' => sprintf('2041-01-03T%02d:45:00+01:00', $hour),
    ]);
}, [8, 9, 10, 11]);
$longPdf = CabinCalendarPdf::render($longBookings, 'tournament', $start, $end);
checkPdf(pageCount($longPdf) > 1, 'Long text should move bookings to additional readable pages.');
$longGroup = $group->invoke(null, [$long], $start, $end);
$longLayout = $layoutMethod->invoke(null, $longGroup['2041-01-03']['cabins']['Kabine 1'], 2239 - $header['bottom']);
checkPdf($longLayout !== null && $longLayout['font_size'] >= 40, 'A long booking must not be shrunk below the readable minimum.');
$rendered = implode(' ', array_merge($longLayout['rows'][0]['title_lines'], $longLayout['rows'][0]['label_lines']));
checkPdf(substr_count($rendered, 'GASTVEREIN') === 42 && substr_count($rendered, 'MANNSCHAFT') === 16,
    'Long booking text must be retained completely.');

try {
    CabinCalendarPdf::render($four, 'unknown', $start, $end);
    throw new RuntimeException('An invalid PDF format must be rejected.');
} catch (InvalidArgumentException $exception) {
    checkPdf(str_contains($exception->getMessage(), 'Format'), 'The format error must be understandable.');
}
echo "Cabin PDF checks passed.\n";
