<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\PrivateDefaults\src;

use Middag\Framework\Tests\Fixture\PrivateDefaults\src\Dto\Ping;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A handler that nothing injects: only the bus finds it.
 *
 * @internal
 */
#[AsMessageHandler]
final class PingHandler
{
    /** @var list<string> */
    public static array $handled = [];

    public function __invoke(Ping $ping): void
    {
        self::$handled[] = $ping->payload;
    }
}
