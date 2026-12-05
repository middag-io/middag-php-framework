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
 * Every use of `static` that is not state.
 *
 * @internal
 */
class LateStaticBinding
{
    public const string NAME = 'x';

    public static function make(): static
    {
        return new static();
    }

    public function name(): string
    {
        $upper = static fn (string $value): string => strtoupper($value);
        $lower = static function (string $value): string {
            return strtolower($value);
        };

        return $upper(static::NAME) . $lower(static::class);
    }
}
