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

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The handler of a pair that always succeeds.
 *
 * @internal
 */
#[AsMessageHandler(priority: 10)]
final class FirstOfTwoHandler
{
    public static int $calls = 0;

    public function __invoke(RetryCommand $command): void
    {
        ++self::$calls;
    }
}
