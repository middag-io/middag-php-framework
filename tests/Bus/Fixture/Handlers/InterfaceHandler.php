<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\Handlers;

use Middag\Framework\Bus\Contract\CommandInterface;
use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Handles every message that implements the interface.
 *
 * @internal
 */
#[AsMessageHandler]
final class InterfaceHandler
{
    public function __invoke(CommandInterface $command): void
    {
        HandlerLog::record('interface:' . $command::class);
    }
}
