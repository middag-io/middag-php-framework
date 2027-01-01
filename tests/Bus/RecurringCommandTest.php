<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use DateTimeImmutable;
use Middag\Framework\Bus\Attribute\RecurringCommand;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Middag\Framework\Tests\Bus\Fixture\Recurring\AsyncRecurringCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\HourlyCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\NightlyCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\RecurringHandler;
use Middag\Framework\Tests\Bus\Fixture\UserContext\SettableUserContextResolver;
use Middag\Framework\Tests\Bus\Support\RecurringContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

/**
 * `#[RecurringCommand]` dispatches a command object on a schedule: a cron form
 * and a frequency form, both through Symfony's `RecurringMessage`, and a read
 * API that tells them apart (FW-008, Scheduler).
 *
 * @internal
 */
#[CoversClass(RecurringCommand::class)]
#[CoversClass(RecurringCommandPass::class)]
final class RecurringCommandTest extends TestCase
{
    protected function setUp(): void
    {
        HandlerLog::reset();
    }

    #[Test]
    public function aCronDeclarationProducesARecurringMessageThatYieldsTheCommand(): void
    {
        $container = RecurringContainer::build([NightlyCommand::class, RecurringHandler::class]);

        $schedule = $container->get('middag.recurring_commands.default');
        self::assertInstanceOf(Schedule::class, $schedule);

        $messages = $schedule->getRecurringMessages();
        self::assertCount(1, $messages);

        $context = new MessageContext('default', 'id', $this->createStub(TriggerInterface::class), new DateTimeImmutable());
        $yielded = iterator_to_array($messages[array_key_first($messages)]->getMessages($context), false);
        $yielded = array_map(static fn (object $message): object => Envelope::wrap($message)->getMessage(), $yielded);

        self::assertEquals([new NightlyCommand()], $yielded);
    }

    #[Test]
    public function theSchedulerDispatchesTheCronCommandOnTheBusAt0300(): void
    {
        $container = RecurringContainer::build([NightlyCommand::class, RecurringHandler::class]);
        $clock = $container->get(ClockInterface::class);
        self::assertInstanceOf(MockClock::class, $clock);

        $transport = $container->get('messenger.transport.scheduler_default');
        $bus = $container->get('messenger.bus.default');

        // 02:59:00 - nothing is due yet.
        self::assertSame([], $this->dispatchDue($transport, $bus));

        $clock->modify('2026-12-04 03:00:01');
        self::assertSame(['nightly'], $this->dispatchDue($transport, $bus));

        // The next firing is the next day, not a minute later.
        $clock->modify('2026-12-04 03:05:00');
        self::assertSame([], $this->dispatchDue($transport, $bus));

        $clock->modify('2026-12-05 03:00:01');
        self::assertSame(['nightly'], $this->dispatchDue($transport, $bus));
    }

    #[Test]
    public function aFrequencyDeclarationDispatchesEveryHour(): void
    {
        $container = RecurringContainer::build([HourlyCommand::class, RecurringHandler::class], '2026-12-04 10:00:00');
        $clock = $container->get(ClockInterface::class);

        $transport = $container->get('messenger.transport.scheduler_hourly');
        $bus = $container->get('messenger.bus.default');

        self::assertSame([], $this->dispatchDue($transport, $bus));

        self::assertSame([], $this->dispatchAt($clock, '2026-12-04 10:30:00', $transport, $bus));
        self::assertSame(['hourly'], $this->dispatchAt($clock, '2026-12-04 11:00:01', $transport, $bus));
        self::assertSame(['hourly'], $this->dispatchAt($clock, '2026-12-04 12:00:01', $transport, $bus));
    }

    #[Test]
    public function theReadApiDistinguishesTheCronFormFromTheFrequencyForm(): void
    {
        $container = RecurringContainer::build(
            [NightlyCommand::class, HourlyCommand::class, RecurringHandler::class],
            publicIds: [RecurringCommandCatalog::class],
        );

        $catalog = $container->get(RecurringCommandCatalog::class);
        self::assertInstanceOf(RecurringCommandCatalog::class, $catalog);

        $byClass = [];

        foreach ($catalog->all() as $declaration) {
            $byClass[$declaration->commandClass] = $declaration;
        }

        $nightly = $byClass[NightlyCommand::class];
        self::assertSame(RecurrenceKind::Cron, $nightly->kind);
        self::assertSame('0 3 * * *', $nightly->cron);
        self::assertNull($nightly->frequencySeconds());

        $hourly = $byClass[HourlyCommand::class];
        self::assertSame(RecurrenceKind::Frequency, $hourly->kind);
        self::assertNull($hourly->cron);
        self::assertSame(3600, $hourly->frequencySeconds());
        self::assertSame('hourly', $hourly->schedule);
        self::assertTrue($catalog->hasCron());
    }

    #[Test]
    public function aRecurringCommandWithTransportsIsRedispatchedToThatTransport(): void
    {
        $container = RecurringContainer::build(
            [AsyncRecurringCommand::class],
            '2026-12-04 10:00:00',
            options: new MessengerOptions(
                transports: ['async' => new TransportOptions('in-memory://'), 'failed' => new TransportOptions('in-memory://')],
                failureTransport: 'failed',
            ),
        );
        $clock = $container->get(ClockInterface::class);
        $transport = $container->get('messenger.transport.scheduler_queued');
        $bus = $container->get('messenger.bus.default');

        // The first receive fixes the start of the schedule.
        $this->dispatchDue($transport, $bus);
        $clock->modify('2026-12-04 10:01:01');

        $sent = $container->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $sent);

        $this->dispatchDue($transport, $bus);

        $messages = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $sent->getSent());
        self::assertEquals([new AsyncRecurringCommand()], $messages);
    }

    #[Test]
    public function aScheduledRedispatchIsSentWithNoUserEvenWhenTheProcessHasOne(): void
    {
        $container = RecurringContainer::build(
            [AsyncRecurringCommand::class],
            '2026-12-04 10:00:00',
            options: new MessengerOptions(
                transports: ['async' => new TransportOptions('in-memory://'), 'failed' => new TransportOptions('in-memory://')],
                failureTransport: 'failed',
            ),
            customize: static function (ContainerBuilder $container): void {
                // The process user (a CLI, a cron user) is not who asked for the work.
                $container->register(UserContextResolverInterface::class, SettableUserContextResolver::class)
                    ->setProperty('userId', 7);
            },
        );
        $clock = $container->get(ClockInterface::class);
        $transport = $container->get('messenger.transport.scheduler_queued');
        $bus = $container->get('messenger.bus.default');

        $this->dispatchDue($transport, $bus, received: true);
        $clock->modify('2026-12-04 10:01:01');
        $this->dispatchDue($transport, $bus, received: true);

        $sent = $container->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $sent);
        self::assertCount(1, $sent->getSent());
        // Up to Symfony 8.1 the redispatch handler dispatches the message
        // again inside the received frame, so it inherits null. From 8.2 the
        // scheduler yields the message with a RedispatchStamp, and the received
        // envelope is sent as it is, never stamped. No user either way, and
        // never the process user.
        self::assertNull($sent->getSent()[0]->last(UserContextStamp::class)?->getUserId(), 'the scheduler message arrives received with no stamp, so its redispatch runs with no user');
    }

    /**
     * @return list<string> what the handlers recorded
     */
    private function dispatchAt(MockClock $clock, string $now, ReceiverInterface $transport, MessageBusInterface $bus): array
    {
        $clock->modify($now);

        return $this->dispatchDue($transport, $bus);
    }

    /**
     * Receives what is due and sends each message through the bus, as the process
     * that consumes `scheduler_<name>` does.
     *
     * @return list<string> what the handlers recorded
     */
    private function dispatchDue(ReceiverInterface $transport, MessageBusInterface $bus, bool $received = false): array
    {
        HandlerLog::reset();

        foreach ($transport->get() as $envelope) {
            self::assertInstanceOf(Envelope::class, $envelope);
            // A Worker adds the ReceivedStamp of the transport it read from.
            $bus->dispatch($received ? $envelope->with(new ReceivedStamp('scheduler_queued')) : $envelope);
        }

        return HandlerLog::$calls;
    }
}
