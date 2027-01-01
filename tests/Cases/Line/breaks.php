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
    'every wait is the first one' => [
        ["{$bus}/Worker/ListedWaitsRetryStrategy.php", '$this->waits[min(RedeliveryStamp::getRetryCountFromEnvelope($message), count($this->waits) - 1)]', '$this->waits[0]'],
    ],
    'a wait has no random part' => [
        ["{$bus}/Worker/ListedWaitsRetryStrategy.php", 'return $wait + random_int(0, (int) ($wait * $this->jitter));', 'return $wait;'],
    ],
    'a wait is almost a second longer' => [
        'by' => ['w09'],
        ["{$bus}/Worker/ListedWaitsRetryStrategy.php", 'return $wait + random_int(', 'return $wait + 999 + random_int('],
    ],
];
