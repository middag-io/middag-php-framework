<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$cache = 'src/Cache';

return [
    'the customer is not in the key' => [
        ["{$cache}/AreaCache.php", '[$owner, ...(is_array($id) ? $id : [$id])]', '[...(is_array($id) ? $id : [$id])]'],
    ],
    'the cache is used inside a transaction' => [
        ["{$cache}/Internal/OpenTransaction.php", 'return $this->endIsSeen() || $this->isOpenByHand();', 'return false;'],
    ],
    'what comes back is not checked' => [
        ["{$cache}/AreaCache.php", "array_key_exists('value', \$kept) && \$area->accepts(\$kept['value'])", "array_key_exists('value', \$kept)"],
    ],
    'there is no pause after a failure' => [
        ["{$cache}/Internal/FailurePause.php", '$this->until = $this->now() + $this->seconds;', '$this->until = null;'],
    ],
    'an entry has no period' => [
        ["{$cache}/AreaCache.php", '$item->expiresAfter($area->seconds);', ''],
    ],
];
