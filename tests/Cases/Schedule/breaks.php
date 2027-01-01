<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$bus = 'src/Bus';

return [
    'every time that was lost runs' => [
        ["{$bus}/Transport/ScheduleTransportFactory.php", '$schedule->processOnlyLastMissedRun(true);', ''],
    ],
    'the hour of a place follows the clock that jumps' => [
        ["{$bus}/Schedule/PlaceHourTrigger.php", "return str_starts_with(\$hour, '*') ? \$recurring :", 'return true ? $recurring :'],
    ],
    'the zone of a schedule does not count' => [
        ["{$bus}/Schedule/PlaceHourTrigger.php", '$this->zone = new DateTimeZone($timezone);', "\$this->zone = new DateTimeZone('UTC');"],
    ],
];
