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

    public static function render(array $events): string
    {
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

    private static function drawDateHeading(GdImage $page, string $label, int $y): int
    {
        $right = self::PAGE_WIDTH - self::MARGIN;
        $lightGray = imagecolorallocate($page, 245, 246, 244);
        $red = imagecolorallocate($page, 225, 20, 27);
        imagefilledrectangle($page, self::MARGIN, $y, $right, $y + 58, $lightGray);
        imagefilledrectangle($page, self::MARGIN, $y, self::MARGIN + 6, $y + 58, $red);
        self::drawText(
            $page,
            $label,
            self::MARGIN + 22,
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

    private static function wrapText(string $text, int $maxWidth, int $fontSize): array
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
            if (self::textWidth($candidate, $fontSize) <= $maxWidth) {
                $line = $candidate;
                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
                $line = '';
            }
            if (self::textWidth($word, $fontSize) <= $maxWidth) {
                $line = $word;
                continue;
            }

            $characters = mb_str_split($word, 1, 'UTF-8');
            foreach ($characters as $character) {
                $candidate = $line . $character;
                if ($line !== '' && self::textWidth($candidate, $fontSize) > $maxWidth) {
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

    private static function textWidth(string $text, int $fontSize): int
    {
        if ($text === '') {
            return 0;
        }
        $box = imagettfbbox($fontSize, 0, self::FONT_PATH, $text);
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
        int $color
    ): void {
        if ($text === '') {
            return;
        }
        if (imagettftext($page, $fontSize, 0, $x, $y, $color, self::FONT_PATH, $text) === false) {
            throw new RuntimeException('Ein Text konnte nicht in das PDF geschrieben werden.');
        }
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
