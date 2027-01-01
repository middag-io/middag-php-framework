<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$listener = 'src/Http/EventListener/RateLimitListener.php';

return [
    'the wait that is told is too short' => [
        [$listener, 'max(1, $wait)', '0'],
    ],
    'insisting while refused makes the wait longer' => [
        'by' => ['r03'],
        [$listener, '->consume()', '->reserve()->getRateLimit()'],
    ],
    'who is above the limit passes' => [
        [$listener, 'if ($limit->isAccepted()) {', 'if (true) {'],
    ],
];
