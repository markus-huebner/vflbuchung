<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use GdImage;
use InvalidArgumentException;
use RuntimeException;

final class CabinCalendarPdf
{
    private const PAGE_WIDTH = 1654;
    private const PAGE_HEIGHT = 2339;
    private const PAGE_WIDTH_POINTS = '595.28';
    private const PAGE_HEIGHT_POINTS = '841.89';
    private const MARGIN = 100;
    private const CONTENT_BOTTOM = self::PAGE_HEIGHT - self::MARGIN;
    private const DATE_HEADING_HEIGHT = 70;
    private const CABIN_SEPARATOR_HEIGHT = 12;
    private const BODY_FONT_SIZE = 21;
    private const BODY_LINE_HEIGHT = 36;
    private const BODY_ROW_PADDING = 26;
    private const FONT_SCALE = 2.0833333333;
    private const FONT_PATH = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
    private const BOLD_FONT_PATH = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
    private const TOURNAMENT_MAX_BOOKINGS = 4;
    private const TOURNAMENT_DATE_TOP = 300;
    private const TOURNAMENT_MIN_FONT_SIZE = 40;
    private const TOURNAMENT_MAX_FONT_SIZE = 74;

    public static function render(
        array $events,
        string $format = 'standard',
        ?DateTimeImmutable $rangeStart = null,
        ?DateTimeImmutable $rangeEnd = null
    ): string
    {
        if (!in_array($format, ['standard', 'tournament'], true)) {
            throw new InvalidArgumentException('Das PDF-Format ist ungültig.');
        }
        if (!extension_loaded('gd') || !function_exists('imagettftext')) {
            throw new RuntimeException('Der PDF-Export benötigt die GD-Erweiterung mit FreeType.');
        }
        if (!is_file(self::FONT_PATH)) {
            throw new RuntimeException('Die Schriftart für den PDF-Export ist nicht verfügbar.');
        }

        $logoPath = dirname(__DIR__) . '/assets/images/vfl-fussball-logo-print.png';
        if (!is_file($logoPath)) {
            throw new RuntimeException('Das Logo für den PDF-Export ist nicht verfügbar.');
        }

        if ($format === 'tournament') {
            if (!is_file(self::BOLD_FONT_PATH)) {
                throw new RuntimeException('Die Schriftart für den Turnier-PDF-Export ist nicht verfügbar.');
            }
            return self::renderTournament($events, $rangeStart, $rangeEnd, $logoPath);
        }

        $groups = self::groupEvents($events);
        $pages = [];
        $page = self::createPage();
        $cursorY = self::drawPageHeader($page, $logoPath);

        if ($groups === []) {
            self::drawText(
                $page,
                'Keine Kabinenbelegungen im gewählten Zeitraum.',
                self::MARGIN,
                $cursorY + 36,
                24,
                self::textColor($page)
            );
        } else {
            foreach ($groups as $day) {
                $firstCabinBookings = reset($day['cabins']);
                $firstBookingLayout = self::layoutBookingRow(self::bookingValues($firstCabinBookings[0]));
                if ($cursorY + self::DATE_HEADING_HEIGHT + $firstBookingLayout['height'] > self::CONTENT_BOTTOM) {
                    $page = self::startNextPage($page, $pages, $logoPath, $cursorY);
                }

                $cursorY = self::drawDateHeading($page, $day['label'], $cursorY);
                $hasCabinSection = false;
                foreach ($day['cabins'] as $bookings) {
                    $firstBookingLayout = self::layoutBookingRow(self::bookingValues($bookings[0]));
                    $separatorHeight = $hasCabinSection ? self::CABIN_SEPARATOR_HEIGHT : 0;
                    if ($cursorY + $separatorHeight + $firstBookingLayout['height'] > self::CONTENT_BOTTOM) {
                        $page = self::startNextPage($page, $pages, $logoPath, $cursorY);
                        $cursorY = self::drawDateHeading($page, $day['label'], $cursorY);
                    }
                    if ($hasCabinSection) {
                        $cursorY = self::drawCabinSeparator($page, $cursorY);
                    }
                    $hasCabinSection = true;

                    foreach ($bookings as $index => $booking) {
                        $layout = $index === 0
                            ? $firstBookingLayout
                            : self::layoutBookingRow(self::bookingValues($booking, false));
                        if ($cursorY + $layout['height'] > self::CONTENT_BOTTOM) {
                            $page = self::startNextPage($page, $pages, $logoPath, $cursorY);
                            $cursorY = self::drawDateHeading($page, $day['label'], $cursorY);
                        }
                        if ($cursorY + $layout['height'] > self::CONTENT_BOTTOM) {
                            throw new RuntimeException('Ein Belegungseintrag ist zu lang für die PDF-Seite.');
                        }
                        self::drawBookingRow($page, $layout, $cursorY);
                        $cursorY += $layout['height'];
                    }
                }
            }
        }

        self::capturePage($page, $pages);
        imagedestroy($page);

        return self::createPdf($pages);
    }

    private static function renderTournament(
        array $events,
        ?DateTimeImmutable $rangeStart,
        ?DateTimeImmutable $rangeEnd,
        string $logoPath
    ): string {
        $groups = self::groupTournamentEvents($events, $rangeStart, $rangeEnd);
        $pages = [];
        foreach ($groups as $day) {
            foreach ($day['cabins'] as $cabin => $bookings) {
                $header = self::tournamentHeaderLayout($cabin);
                $offset = 0;
                while ($offset < count($bookings)) {
                    $count = min(self::TOURNAMENT_MAX_BOOKINGS, count($bookings) - $offset);
                    $layout = null;
                    while ($count > 0 && $layout === null) {
                        $layout = self::tournamentBookingLayout(
                            array_slice($bookings, $offset, $count),
                            self::CONTENT_BOTTOM - $header['bottom']
                        );
                        if ($layout === null) {
                            $count--;
                        }
                    }
                    if ($layout === null) {
                        throw new InvalidArgumentException(
                            'Ein Belegungstext ist für die Turnierausgabe zu lang. Bitte kürze ihn.'
                        );
                    }
                    $page = self::createPage();
                    self::drawTournamentPage($page, $day['label'], $header, $layout, $logoPath);
                    self::capturePage($page, $pages);
                    imagedestroy($page);
                    $offset += $count;
                }
            }
        }
        if ($pages === []) {
            $page = self::createPage();
            $cursorY = self::drawPageHeader($page, $logoPath);
            $lines = self::wrapText(
                'KEINE KABINENBELEGUNGEN IM GEWÄHLTEN ZEITRAUM.',
                self::PAGE_WIDTH - 2 * self::MARGIN,
                40,
                self::BOLD_FONT_PATH
            );
            foreach ($lines as $index => $line) {
                self::drawCenteredText($page, $line, $cursorY + 70 + $index * 70, 40,
                    self::textColor($page), self::BOLD_FONT_PATH);
            }
            self::capturePage($page, $pages);
            imagedestroy($page);
        }
        return self::createPdf($pages);
    }

    private static function groupTournamentEvents(
        array $events,
        ?DateTimeImmutable $rangeStart,
        ?DateTimeImmutable $rangeEnd
    ): array {
        $timezone = new DateTimeZone('Europe/Berlin');
        $rangeStart = $rangeStart?->setTimezone($timezone);
        $rangeEnd = $rangeEnd?->setTimezone($timezone);
        $groups = [];
        foreach (self::groupEvents($events) as $day) {
            foreach ($day['cabins'] as $cabin => $bookings) {
                foreach ($bookings as $booking) {
                    $start = $booking['start'];
                    $end = $booking['end'];
                    if ($rangeStart !== null && $start < $rangeStart) {
                        $start = $rangeStart;
                    }
                    if ($rangeEnd !== null && $end > $rangeEnd) {
                        $end = $rangeEnd;
                    }
                    while ($start < $end) {
                        $nextDay = $start->setTime(0, 0)->modify('+1 day');
                        $segmentEnd = $end < $nextDay ? $end : $nextDay;
                        $dateKey = $start->format('Y-m-d');
                        $groups[$dateKey] ??= ['label' => self::formatDate($start), 'cabins' => []];
                        $segment = $booking;
                        $segment['start'] = $start;
                        $segment['end'] = $segmentEnd;
                        $groups[$dateKey]['cabins'][$cabin][] = $segment;
                        $start = $segmentEnd;
                    }
                }
            }
        }
        ksort($groups);
        foreach ($groups as &$day) {
            uksort($day['cabins'], 'strnatcasecmp');
            foreach ($day['cabins'] as &$bookings) {
                usort($bookings, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
            }
            unset($bookings);
        }
        unset($day);
        return $groups;
    }

    private static function tournamentHeaderLayout(string $cabin): array
    {
        $name = mb_strtoupper(trim($cabin), 'UTF-8');
        for ($size = 64; $size >= self::TOURNAMENT_MIN_FONT_SIZE; $size -= 2) {
            $lines = self::wrapText($name, self::PAGE_WIDTH - 2 * self::MARGIN, $size, self::BOLD_FONT_PATH);
            $lineHeight = (int) ceil($size * 1.65);
            $bottom = 460 + count($lines) * $lineHeight + 30;
            if ($bottom <= 900) {
                return ['lines' => $lines, 'font_size' => $size, 'line_height' => $lineHeight, 'bottom' => $bottom];
            }
        }
        throw new InvalidArgumentException('Der Kabinenname ist für die Turnierausgabe zu lang.');
    }

    private static function tournamentBookingLayout(array $bookings, int $availableHeight): ?array
    {
        $width = self::PAGE_WIDTH - 2 * self::MARGIN - 24;
        for ($size = self::TOURNAMENT_MAX_FONT_SIZE; $size >= self::TOURNAMENT_MIN_FONT_SIZE; $size -= 2) {
            $lineHeight = (int) ceil($size * 1.65);
            $timeSize = (int) round($size * 0.6);
            $timeLineHeight = (int) ceil($timeSize * 1.65);
            $rows = [];
            $usedHeight = 0;
            foreach ($bookings as $booking) {
                $event = $booking['event'];
                $title = trim(implode(' – ', array_filter([
                    trim((string) ($event['team_name'] ?? '')),
                    trim((string) ($event['title'] ?? $event['display_title'] ?? '')),
                ], static fn(string $value): bool => $value !== '')));
                $time = $booking['start']->format('H:i') . ' - ' . $booking['end']->format('H:i') . ' UHR';
                $titleLines = self::wrapText(mb_strtoupper($title, 'UTF-8'), $width, $size);
                $label = trim((string) ($event['cabin_label'] ?? ''));
                $labelLines = $label === '' ? []
                    : self::wrapText(mb_strtoupper($label, 'UTF-8'), $width, $size);
                $height = (count($titleLines) + count($labelLines)) * $lineHeight + $timeLineHeight + 30;
                $rows[] = [
                    'title_lines' => $titleLines, 'time' => $time,
                    'label_lines' => $labelLines, 'height' => $height,
                ];
                $usedHeight += $height;
            }
            if ($usedHeight <= $availableHeight) {
                return [
                    'rows' => $rows, 'font_size' => $size, 'line_height' => $lineHeight,
                    'time_font_size' => $timeSize, 'time_line_height' => $timeLineHeight,
                    'used_height' => $usedHeight,
                ];
            }
        }
        return null;
    }

    private static function drawTournamentPage(
        GdImage $page, string $date, array $header, array $layout, string $logoPath
    ): void
    {
        $color = self::textColor($page);
        self::drawPageHeader($page, $logoPath);
        self::drawDateHeading($page, $date, self::TOURNAMENT_DATE_TOP, true, false);
        foreach ($header['lines'] as $index => $line) {
            self::drawCenteredText($page, $line, 460 + $index * $header['line_height'],
                $header['font_size'], $color, self::BOLD_FONT_PATH);
        }
        $extra = (self::CONTENT_BOTTOM - $header['bottom'] - $layout['used_height']) / count($layout['rows']);
        $y = (float) $header['bottom'];
        foreach ($layout['rows'] as $row) {
            $baseline = $y + $extra / 4 + 15 + $layout['line_height'] * 0.8;
            foreach ($row['title_lines'] as $index => $line) {
                self::drawCenteredText($page, $line,
                    (int) round($baseline + $index * $layout['line_height']),
                    $layout['font_size'], $color);
            }
            $timeBaseline = $baseline + count($row['title_lines']) * $layout['line_height']
                - $layout['line_height'] * 0.8 + $layout['time_line_height'] * 0.8;
            self::drawCenteredText($page, $row['time'],
                (int) round($timeBaseline), $layout['time_font_size'], $color);
            $labelBaseline = $timeBaseline + $layout['time_line_height'] * 0.2 + $layout['line_height'] * 0.8;
            foreach ($row['label_lines'] as $index => $line) {
                self::drawCenteredText($page, $line,
                    (int) round($labelBaseline + $index * $layout['line_height']),
                    $layout['font_size'], $color);
            }
            $y += $row['height'] + $extra;
        }
    }

    private static function groupEvents(array $events): array
    {
        $timezone = new DateTimeZone('Europe/Berlin');
        $normalized = [];
        foreach ($events as $event) {
            if (!is_array($event) || !is_string($event['start'] ?? null) || !is_string($event['end'] ?? null)) {
                throw new InvalidArgumentException('Ein Belegungseintrag enthält ungültige Zeitangaben.');
            }
            try {
                $start = (new DateTimeImmutable($event['start']))->setTimezone($timezone);
                $end = (new DateTimeImmutable($event['end']))->setTimezone($timezone);
            } catch (\Exception $exception) {
                throw new InvalidArgumentException('Ein Belegungseintrag enthält ungültige Zeitangaben.', 0, $exception);
            }
            if ($end <= $start) {
                throw new InvalidArgumentException('Ein Belegungseintrag hat eine ungültige Dauer.');
            }

            $normalized[] = [
                'event' => $event,
                'start' => $start,
                'end' => $end,
                'date_key' => $start->format('Y-m-d'),
                'date_label' => self::formatDate($start),
                'cabin' => trim((string) ($event['resource_name'] ?? '')) ?: 'Kabine nicht angegeben',
            ];
        }

        usort($normalized, static function (array $left, array $right): int {
            return strcmp($left['date_key'], $right['date_key'])
                ?: strnatcasecmp($left['cabin'], $right['cabin'])
                ?: ($left['start']->getTimestamp() <=> $right['start']->getTimestamp());
        });

        $groups = [];
        foreach ($normalized as $booking) {
            $dateKey = $booking['date_key'];
            $cabin = $booking['cabin'];
            $groups[$dateKey] ??= ['label' => $booking['date_label'], 'cabins' => []];
            $groups[$dateKey]['cabins'][$cabin] ??= [];
            $groups[$dateKey]['cabins'][$cabin][] = $booking;
        }

        return $groups;
    }

    private static function bookingValues(array $booking, bool $showCabin = true): array
    {
        $start = $booking['start'];
        $end = $booking['end'];
        $period = $start->format('Y-m-d') === $end->format('Y-m-d')
            ? $start->format('H:i') . ' - ' . $end->format('H:i')
            : self::formatDate($start) . ' ' . $start->format('H:i')
                . ' - ' . self::formatDate($end) . ' ' . $end->format('H:i');

        $event = $booking['event'];
        $title = (string) ($event['title'] ?? '');
        if ($title === '') {
            $title = (string) ($event['display_title'] ?? '');
        }
        $team = trim((string) ($event['team_name'] ?? ''));
        $title = $team === '' ? $title : ($title === '' ? $team : $team . ' – ' . $title);
        $label = trim((string) ($event['cabin_label'] ?? ''));
        if ($label !== '') {
            $title = $title === '' ? $label : $title . ' – ' . $label;
        }
        $type = (string) ($event['event_type_name'] ?? '');
        if ($type === '') {
            $type = (string) ($event['event_type'] ?? 'Belegung');
        }
        $cabin = $showCabin
            ? trim((string) ($booking['cabin'] ?? '')) ?: 'Kabine nicht angegeben'
            : '';

        return [$cabin, $period, $title, $type];
    }

    private static function formatDate(DateTimeImmutable $date): string
    {
        $weekdays = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
        return $weekdays[(int) $date->format('N') - 1] . ', ' . $date->format('d.m.Y');
    }

    private static function createPage(): GdImage
    {
        $page = imagecreatetruecolor(self::PAGE_WIDTH, self::PAGE_HEIGHT);
        if (!$page instanceof GdImage) {
            throw new RuntimeException('Die PDF-Seite konnte nicht erstellt werden.');
        }
        $white = imagecolorallocate($page, 255, 255, 255);
        imagefill($page, 0, 0, $white);
        imageantialias($page, true);

        return $page;
    }

    private static function drawPageHeader(GdImage $page, string $logoPath): int
    {
        $logo = imagecreatefrompng($logoPath);
        if (!$logo instanceof GdImage) {
            throw new RuntimeException('Das Logo für den PDF-Export konnte nicht geladen werden.');
        }
        $logoWidth = 440;
        $logoHeight = (int) round(imagesy($logo) * $logoWidth / imagesx($logo));
        imagecopyresampled(
            $page,
            $logo,
            self::MARGIN,
            105,
            0,
            0,
            $logoWidth,
            $logoHeight,
            imagesx($logo),
            imagesy($logo)
        );
        imagedestroy($logo);

        $titleSize = (int) round(22 * self::FONT_SCALE);
        $title = 'Kabinenbelegung';
        $titleWidth = self::textWidth($title, $titleSize);
        self::drawText(
            $page,
            $title,
            self::PAGE_WIDTH - self::MARGIN - $titleWidth,
            163,
            $titleSize,
            self::textColor($page)
        );

        $red = imagecolorallocate($page, 225, 20, 27);
        imagefilledrectangle(
            $page,
            self::MARGIN,
            211,
            self::PAGE_WIDTH - self::MARGIN,
            215,
            $red
        );

        return 250;
    }

    private static function drawDateHeading(
        GdImage $page, string $label, int $y, bool $centered = false, bool $background = true
    ): int
    {
        if ($background) {
            $right = self::PAGE_WIDTH - self::MARGIN;
            $lightGray = imagecolorallocate($page, 245, 246, 244);
            $red = imagecolorallocate($page, 225, 20, 27);
            imagefilledrectangle($page, self::MARGIN, $y, $right, $y + 58, $lightGray);
            imagefilledrectangle($page, self::MARGIN, $y, self::MARGIN + 6, $y + 58, $red);
        }
        self::drawText(
            $page,
            $label,
            $centered ? (int) round((self::PAGE_WIDTH - self::textWidth($label, (int) round(12 * self::FONT_SCALE))) / 2)
                : self::MARGIN + 22,
            $y + 41,
            (int) round(12 * self::FONT_SCALE),
            self::textColor($page)
        );

        return $y + self::DATE_HEADING_HEIGHT;
    }

    private static function drawCabinSeparator(GdImage $page, int $y): int
    {
        $darkGray = imagecolorallocate($page, 85, 85, 85);
        imagesetthickness($page, 2);
        imageline($page, self::MARGIN, $y - 8, self::PAGE_WIDTH - self::MARGIN, $y - 8, $darkGray);
        imagesetthickness($page, 1);

        return $y + self::CABIN_SEPARATOR_HEIGHT;
    }

    private static function layoutBookingRow(array $values): array
    {
        $contentWidth = self::PAGE_WIDTH - 2 * self::MARGIN;
        $columnWidths = [
            (int) round($contentWidth * 0.18),
            (int) round($contentWidth * 0.18),
            (int) round($contentWidth * 0.44),
        ];
        $columnWidths[] = $contentWidth - $columnWidths[0] - $columnWidths[1];
        $lines = [];
        foreach ($values as $index => $value) {
            $lines[] = self::wrapText(
                (string) $value,
                $columnWidths[$index] - 24,
                self::BODY_FONT_SIZE
            );
        }
        $lineCount = max(array_map('count', $lines));

        return [
            'lines' => $lines,
            'column_widths' => $columnWidths,
            'height' => max(58, $lineCount * self::BODY_LINE_HEIGHT + self::BODY_ROW_PADDING),
        ];
    }

    private static function drawBookingRow(GdImage $page, array $layout, int $y): void
    {
        $x = self::MARGIN + 12;
        $color = self::textColor($page);
        foreach ($layout['lines'] as $index => $lines) {
            foreach ($lines as $lineIndex => $line) {
                self::drawText(
                    $page,
                    $line,
                    $x,
                    $y + 27 + $lineIndex * self::BODY_LINE_HEIGHT,
                    self::BODY_FONT_SIZE,
                    $color
                );
            }
            $x += $layout['column_widths'][$index];
        }
    }

    private static function wrapText(string $text, int $maxWidth, int $fontSize, string $fontPath = self::FONT_PATH): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '') {
            return [''];
        }
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            throw new InvalidArgumentException('Ein Belegungstext enthält ungültige Zeichen.');
        }

        $lines = [];
        $line = '';
        foreach ($words as $word) {
            $candidate = $line === '' ? $word : $line . ' ' . $word;
            if (self::textWidth($candidate, $fontSize, $fontPath) <= $maxWidth) {
                $line = $candidate;
                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
                $line = '';
            }
            if (self::textWidth($word, $fontSize, $fontPath) <= $maxWidth) {
                $line = $word;
                continue;
            }

            $characters = mb_str_split($word, 1, 'UTF-8');
            foreach ($characters as $character) {
                $candidate = $line . $character;
                if ($line !== '' && self::textWidth($candidate, $fontSize, $fontPath) > $maxWidth) {
                    $lines[] = $line;
                    $line = $character;
                } else {
                    $line = $candidate;
                }
            }
        }
        if ($line !== '' || $lines === []) {
            $lines[] = $line;
        }

        return $lines;
    }

    private static function textWidth(string $text, int $fontSize, string $fontPath = self::FONT_PATH): int
    {
        if ($text === '') {
            return 0;
        }
        $box = imagettfbbox($fontSize, 0, $fontPath, $text);
        if ($box === false) {
            throw new RuntimeException('Ein Text konnte nicht für den PDF-Export vermessen werden.');
        }

        return (int) abs($box[2] - $box[0]);
    }

    private static function drawText(
        GdImage $page,
        string $text,
        int $x,
        int $y,
        int $fontSize,
        int $color,
        string $fontPath = self::FONT_PATH
    ): void {
        if ($text === '') {
            return;
        }
        if (imagettftext($page, $fontSize, 0, $x, $y, $color, $fontPath, $text) === false) {
            throw new RuntimeException('Ein Text konnte nicht in das PDF geschrieben werden.');
        }
    }

    private static function drawCenteredText(
        GdImage $page,
        string $text,
        int $y,
        int $fontSize,
        int $color,
        string $fontPath = self::FONT_PATH
    ): void {
        self::drawText($page, $text, (int) round((self::PAGE_WIDTH - self::textWidth($text, $fontSize, $fontPath)) / 2),
            $y, $fontSize, $color, $fontPath);
    }

    private static function textColor(GdImage $page): int
    {
        return imagecolorallocate($page, 22, 18, 15);
    }

    private static function startNextPage(GdImage $page, array &$pages, string $logoPath, int &$cursorY): GdImage
    {
        self::capturePage($page, $pages);
        imagedestroy($page);
        $nextPage = self::createPage();
        $cursorY = self::drawPageHeader($nextPage, $logoPath);

        return $nextPage;
    }

    private static function capturePage(GdImage $page, array &$pages): void
    {
        ob_start();
        $success = imagejpeg($page, null, 90);
        $jpeg = ob_get_clean();
        if (!$success || !is_string($jpeg) || $jpeg === '') {
            throw new RuntimeException('Eine PDF-Seite konnte nicht gerendert werden.');
        }
        $pages[] = $jpeg;
    }

    private static function createPdf(array $pages): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
        ];
        $pageReferences = [];
        foreach ($pages as $index => $jpeg) {
            $pageObject = 3 + $index * 3;
            $imageObject = $pageObject + 1;
            $contentObject = $pageObject + 2;
            $pageReferences[] = $pageObject . ' 0 R';
            $objects[$pageObject] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '
                . self::PAGE_WIDTH_POINTS . ' ' . self::PAGE_HEIGHT_POINTS
                . '] /Resources << /XObject << /Im0 ' . $imageObject
                . ' 0 R >> >> /Contents ' . $contentObject . ' 0 R >>';
            $objects[$imageObject] = '<< /Type /XObject /Subtype /Image /Width '
                . self::PAGE_WIDTH . ' /Height ' . self::PAGE_HEIGHT
                . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '
                . strlen($jpeg) . " >>\nstream\n" . $jpeg . "\nendstream";
            $content = "q\n" . self::PAGE_WIDTH_POINTS . " 0 0 " . self::PAGE_HEIGHT_POINTS
                . " 0 0 cm\n/Im0 Do\nQ\n";
            $objects[$contentObject] = '<< /Length ' . strlen($content) . " >>\nstream\n"
                . $content . 'endstream';
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageReferences)
            . '] /Count ' . count($pages) . ' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        for ($number = 1; $number <= count($objects); $number++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$number]);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n"
            . "startxref\n" . $xrefOffset . "\n%%EOF";

        return $pdf;
    }
}
