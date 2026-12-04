<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Serializer\Fixture;

use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The handler of a pair that fails once, after the first one succeeded.
 *
 * @internal
 */
#[AsMessageHandler(priority: 0)]
final class SecondOfTwoHandler
{
    public static int $failuresLeft = 1;

    public static int $calls = 0;

    public function __invoke(RetryCommand $command): void
    {
        ++self::$calls;

        if (self::$failuresLeft > 0) {
            --self::$failuresLeft;

            throw new RuntimeException('second handler down');
        }
    }
}
