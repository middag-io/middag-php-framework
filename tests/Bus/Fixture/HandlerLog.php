<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture;

/**
 * What the handler fixtures did, in call order.
 *
 * @internal
 */
final class HandlerLog
{
    /** @var list<string> */
    public static array $calls = [];

    public static function record(string $call): void
    {
        self::$calls[] = $call;
    }

    public static function reset(): void
    {
        self::$calls = [];
    }
}
