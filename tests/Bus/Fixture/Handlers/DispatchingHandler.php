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

use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Middag\Framework\Tests\Bus\Fixture\OtherMessage;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Dispatches a follow-up from inside its own handling, to run after this handler returns.
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class DispatchingHandler
{
    public function __construct(private MessageBusInterface $bus) {}

    public function __invoke(RecordCommand $command): void
    {
        HandlerLog::record('dispatching:start');
        $this->bus->dispatch(new OtherMessage('follow-up'), [new DispatchAfterCurrentBusStamp()]);
        HandlerLog::record('dispatching:end');
    }
}
