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
    'the pause after a failure is one second' => [
        'by' => ['k27'],
        ["{$cache}/CacheBindings.php", 'public const int DEFAULT_FAILURE_PAUSE = 30;', 'public const int DEFAULT_FAILURE_PAUSE = 1;'],
    ],
    'every application has the same namespace' => [
        'by' => ['k03'],
        ["{$cache}/CacheBindings.php", 'return new FilesystemAdapter($namespace, $defaultLifetime, $directory);', "return new FilesystemAdapter('', \$defaultLifetime, \$directory);"],
    ],
    'the clearing of a group does not reach the pool' => [
        'by' => ['k20'],
        ["{$cache}/Internal/TagAwareGuardedPool.php", 'static fn (): bool => $pool->invalidateTags($tags)', 'static fn (): bool => true'],
    ],
    'the clearing of a group clears the whole pool' => [
        'by' => ['k21'],
        ["{$cache}/Internal/TagAwareGuardedPool.php", 'static fn (): bool => $pool->invalidateTags($tags)', 'static fn (): bool => $pool->clear()'],
    ],
    'what the area does not accept is kept' => [
        'by' => ['k24'],
        ["{$cache}/AreaCache.php", 'if (!$area->accepts($value)) {', 'if (false) {'],
        ["{$cache}/AreaCache.php", "array_key_exists('value', \$kept) && \$area->accepts(\$kept['value'])", "array_key_exists('value', \$kept)"],
    ],
    'entries made together end together' => [
        'by' => ['k31'],
        ["{$cache}/AreaCache.php", 'return $seconds - random_int(0, intdiv($seconds, 10));', 'return $seconds;'],
    ],
    'an entry lasts longer than the period' => [
        'by' => ['k31'],
        ["{$cache}/AreaCache.php", 'return $seconds - random_int(0, intdiv($seconds, 10));', 'return $seconds + random_int(0, intdiv($seconds, 10));'],
    ],
    'what does not exist is kept for the whole period' => [
        'by' => ['k33'],
        ["{$cache}/AreaCache.php", '$value === null ? $area->absentSeconds : $area->seconds', '$area->seconds'],
    ],
    'an entry has no period' => [
        ["{$cache}/AreaCache.php", '$item->expiresAfter(self::secondsOf($area, $loaded[0]));', ''],
    ],
];
