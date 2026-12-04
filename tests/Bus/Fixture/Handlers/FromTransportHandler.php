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

use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommand;
use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs only for a message that was received from the `low` transport.
 *
 * @internal
 */
#[AsMessageHandler(fromTransport: 'low')]
final class FromTransportHandler
{
    public function __invoke(AsyncRoutedCommand $command): void
    {
        HandlerLog::record('from-transport:' . $command->value);
    }
}
