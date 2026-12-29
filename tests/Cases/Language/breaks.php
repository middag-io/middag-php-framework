<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$source = 'src';

return [
    'the log says the same text again' => [
        ["{$source}/Translation/ScreenText.php", '$this->told[$mark] = true;', ''],
    ],
    'the values of two languages are not compared' => [
        ["{$source}/Translation/CatalogueComparison.php", 'if (self::valuesOf($text) !== self::valuesOf($texts[$key])', 'if (false'],
    ],
    'the zone of the application is not read' => [
        ["{$source}/Shared/Date/IsoDateParser.php", '$this->timeZones = $timeZones ?? new UtcInputTimeZoneProvider();', '$this->timeZones = new UtcInputTimeZoneProvider();'],
    ],
];
