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
 * Fails the first `$failuresLeft` calls, then succeeds.
 *
 * @internal
 */
#[AsMessageHandler]
final class FlakyHandler
{
    public static int $failuresLeft = 0;

    public static int $calls = 0;

    public function __invoke(RetryCommand $command): void
    {
        ++self::$calls;

        if (self::$failuresLeft > 0) {
            --self::$failuresLeft;

            throw new RuntimeException('flaky handler down', 7);
        }
    }
}
