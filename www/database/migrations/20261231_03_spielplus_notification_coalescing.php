<?php
declare(strict_types=1);

use App\DatabaseSetup;

return static function (DatabaseSetup $setup): void {
    $setup->addSpielplusOccurrenceTracking();
};
