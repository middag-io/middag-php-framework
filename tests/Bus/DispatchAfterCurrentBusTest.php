<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Middag\Framework\Tests\Bus\Fixture\Handlers\DispatchingHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\OtherMessageHandler;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Middleware\DispatchAfterCurrentBusMiddleware;
use Symfony\Component\Messenger\Middleware\FailedMessageProcessingMiddleware;
use Symfony\Component\Messenger\Middleware\RejectRedeliveredMessageMiddleware;

/**
 * `DispatchAfterCurrentBusMiddleware` sits in the default stack where Symfony
 * puts it, so a message dispatched with `DispatchAfterCurrentBusStamp` from a
 * handler runs once that handler has returned (FW-008, Definitions).
 *
 * @internal
 */
#[CoversNothing]
final class DispatchAfterCurrentBusTest extends TestCase
{
    protected function setUp(): void
    {
        HandlerLog::reset();
    }

    #[Test]
    public function itSitsBetweenTheRedeliveryGuardAndTheFailedProcessingMiddleware(): void
    {
        $stack = BusContainer::stack(BusContainer::build()->get('messenger.bus.default'));

        $position = array_search(DispatchAfterCurrentBusMiddleware::class, $stack, true);

        self::assertIsInt($position);
        self::assertSame(RejectRedeliveredMessageMiddleware::class, $stack[$position - 1]);
        self::assertContains(FailedMessageProcessingMiddleware::class, array_slice($stack, $position + 1));
    }

    #[Test]
    public function aStampedFollowUpRunsAfterTheDispatchingHandlerReturns(): void
    {
        $bus = BusContainer::build([DispatchingHandler::class, OtherMessageHandler::class])->get('messenger.bus.default');

        $bus->dispatch(new RecordCommand('a'));

        self::assertSame(['dispatching:start', 'dispatching:end', 'other:follow-up'], HandlerLog::$calls);
    }
}
