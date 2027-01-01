<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$logging = 'src/Logging';

return [
    'the detailed log of one part is the one of all' => [
        ["{$logging}/DebugSwitch.php", "'log.debug.' . hash('xxh128', \$part)", "'log.debug.all'"],
    ],
    'the detailed log is on only for the process that turned it on' => [
        'by' => ['t02'],
        ["{$logging}/DebugSwitch.php", '$this->read[$part][1] = $this->until($part);', ''],
    ],
    'the detailed log does not go off' => [
        ["{$logging}/DebugSwitch.php", 'return $this->read[$part][1] > $now;', 'return $this->read[$part][1] > 0;'],
    ],
    'the detailed log has no longest time' => [
        ["{$logging}/DebugSwitch.php", 'if ($seconds < 1 || $seconds > self::MAX_SECONDS) {', 'if ($seconds < 1) {'],
    ],
    'the line does not say the version' => [
        ["{$logging}/LogTrace.php", "'version' => \$this->version,", "'version' => self::UNKNOWN,"],
    ],
];
