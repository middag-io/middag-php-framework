<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Cache\App\src;

use RuntimeException;

/** The cache server of the case: every application of the case uses the same one. */
final class Store
{
    public static bool $up = true;

    public static bool $full = false;

    /** How many times somebody asked while it was down. */
    public static int $waited = 0;

    /** Whether the pool can be cleared by tag. */
    public static bool $tags = false;

    /** @var array<string, array{value: string, seconds: int, until: int}> */
    public static array $entries = [];

    public static function reset(bool $tags): void
    {
        [self::$up, self::$full, self::$waited, self::$tags, self::$entries] = [true, false, 0, $tags, []];
    }

    public static function answer(): void
    {
        if (!self::$up) {
            ++self::$waited;

            throw new RuntimeException('connection refused');
        }
    }

    public static function get(string $id): ?string
    {
        self::answer();
        $entry = self::$entries[$id] ?? null;

        return $entry === null || $entry['until'] <= CaseClock::$now ? null : $entry['value'];
    }

    public static function set(string $id, string $value, int $seconds): void
    {
        self::answer();

        if (self::$full) {
            throw new RuntimeException('no memory left');
        }

        self::$entries[$id] = ['value' => $value, 'seconds' => $seconds, 'until' => $seconds > 0 ? CaseClock::$now + $seconds : PHP_INT_MAX];
    }

    /** @return list<string> the entries of one area, by the name that the library gives them */
    public static function of(string $area): array
    {
        return array_values(array_filter(array_map(strval(...), array_keys(self::$entries)), static fn (string $id): bool => str_contains($id, ":{$area}.")));
    }
}
