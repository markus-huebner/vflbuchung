<?php
declare(strict_types=1);

require dirname(__DIR__) . '/www/vendor/autoload.php';

foreach ([null, ['role' => 'trainer'], ['role' => 'manager'], ['role' => 'admin']] as $user) {
    $html = App\Views::calendar($user, 'test-csrf', []);
    foreach (['data-calendar-resource="cabin"', 'data-calendar-view="cabin"', 'data-calendar-legend="cabin"', 'data-calendar-print'] as $element) {
        if (str_contains($html, $element) !== ($user !== null)) {
            throw new RuntimeException('Unexpected cabin calendar visibility for ' . ($user['role'] ?? 'anonymous') . ': ' . $element);
        }
    }
}
echo "Calendar privacy view checks passed.\n";
