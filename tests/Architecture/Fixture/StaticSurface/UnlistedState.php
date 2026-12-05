<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture\Fixture\StaticSurface;

/**
 * A static property and a function-static variable that no list names.
 *
 * @internal
 */
final class UnlistedState
{
    private static ?string $cache = null;

    public function counter(): int
    {
        static $calls = 0;

        return ++$calls + \strlen((string) self::$cache);
    }
}
