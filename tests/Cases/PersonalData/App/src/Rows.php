<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\PersonalData\App\src;

/** What the application keeps. */
final class Rows
{
    /** @var array<string, array{source: string, person: null|string, text: null|string, detached: bool}> */
    public static array $all = [];

    /** The place that fails, if any. */
    public static ?string $fails = null;

    /** After how many places the process dies. */
    public static ?int $diesAfter = null;

    public static int $erased = 0;

    /** @return array<string, array{source: string, person: null|string, text: null|string, detached: bool}> */
    public static function of(string $source, string $person): array
    {
        return array_filter(self::$all, static fn (array $row): bool => $row['source'] === $source && $row['person'] === $person);
    }
}
