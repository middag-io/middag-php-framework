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

use LogicException;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Middag\Framework\Tests\Bus\Fixture\Recurring\ServiceCallTask;
use Middag\Framework\Tests\Bus\Fixture\ScheduledTaskOnTransportFixture;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use Middag\Framework\Tests\Bus\Support\RecurringContainer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Envelope;

/**
 * `#[AsCronTask]` and `#[AsPeriodicTask]` work exactly as Symfony defines them,
 * through `AddScheduleMessengerPass`: the schedule carries a service call, not a
 * command (FW-008, Scheduler).
 *
 * @internal
 */
#[CoversNothing]
final class AsCronTaskTest extends TestCase
{
    protected function setUp(): void
    {
        HandlerLog::reset();
    }

    #[Test]
    public function aCronTaskAndAPeriodicTaskRunAServiceCall(): void
    {
        $container = RecurringContainer::build([ServiceCallTask::class], '2026-12-04 02:00:00');
        $clock = $container->get(ClockInterface::class);
        $transport = $container->get('messenger.transport.scheduler_tasks');
        $bus = $container->get('messenger.bus.default');

        foreach ($transport->get() as $envelope) {
            $bus->dispatch($envelope);
        }

        self::assertSame([], HandlerLog::$calls);

        // 03:00:01 - the cron task is due, and so is the hourly one (03:00:00 after 02:00:00).
        $clock->modify('2026-12-04 03:00:01');

        foreach ($transport->get() as $envelope) {
            self::assertInstanceOf(Envelope::class, $envelope);
            $bus->dispatch($envelope);
        }

        sort(HandlerLog::$calls);
        self::assertSame(['cron-task', 'periodic-task'], HandlerLog::$calls);
    }

    #[Test]
    public function transportsOnATaskThatReachesACommandSerializerTransportFailTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(ScheduledTaskOnTransportFixture::class);
        $this->expectExceptionMessage('whose serializer is ' . CommandSerializer::class);

        BusContainer::build([ScheduledTaskOnTransportFixture::class], new MessengerOptions(
            transports: [
                'async' => new TransportOptions('in-memory://'),
                'failed' => new TransportOptions('in-memory://'),
            ],
            failureTransport: 'failed',
        ));
    }
}
