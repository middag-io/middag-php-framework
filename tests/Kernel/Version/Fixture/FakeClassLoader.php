<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Version\Fixture;

/**
 * A Composer loader whose registered vendor directories a test sets.
 *
 * @internal
 */
final class FakeClassLoader
{
    /** @var array<string, object> */
    public static array $loaders = [];

    /**
     * @return array<string, object>
     */
    public static function getRegisteredLoaders(): array
    {
        return self::$loaders;
    }
}
