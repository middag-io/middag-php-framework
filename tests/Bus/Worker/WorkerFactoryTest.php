<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Worker;

use Composer\InstalledVersions;
use LogicException;
use Middag\Framework\Bus\Worker\WorkerFactory;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Middag\Framework\Bus\Worker\WorkerServices;
use Middag\Framework\Tests\Bus\Fixture\ResettableCounter;
use Middag\Framework\Tests\Bus\Worker\Fixture\WorkerJob;
use Middag\Framework\Tests\Bus\Worker\Fixture\WorkerJobHandler;
use Middag\Framework\Tests\Bus\Worker\Support\WorkerContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;

/**
 * The worker built by the factory behaves like Symfony's own: limits, idle stop,
 * retry up to `max_retries`, failure transport, no retry for an unrecoverable
 * exception, services reset between messages (FW-008, The worker).
 *
 * @internal
 */
#[CoversClass(WorkerFactory::class)]
#[CoversClass(WorkerRunOptions::class)]
#[CoversClass(WorkerServices::class)]
final class WorkerFactoryTest extends TestCase
{
    #[Test]
    public function itStopsOnTheMessageLimit(): void
    {
        $container = WorkerContainer::build();
        $bus = $container->get('messenger.bus.default');

        foreach (['a', 'b', 'c'] as $value) {
            $bus->dispatch(new WorkerJob($value));
        }

        WorkerContainer::factory($container)->run(
            ['async' => WorkerContainer::async($container)],
            new WorkerRunOptions(messageLimit: 2, sleepMicroseconds: 0),
        );

        self::assertSame(['a', 'b'], WorkerJobHandler::$attempts);
    }

    #[Test]
    public function itStopsOnTheTimeLimit(): void
    {
        $container = WorkerContainer::build();
        $version = InstalledVersions::getVersion('symfony/messenger');
        $modern = $version !== null && version_compare($version, '8.0.0.0', '>=');
        // 7.x: Symfony's listener reads the real clock; 8.x: the Worker reads the injected one.
        $clock = $modern ? new MockClock() : new Clock();
        $factory = new WorkerFactory(
            $container->get('event_dispatcher'),
            $container->get('messenger.bus.default'),
            clock: $clock,
        );
        $start = (float) $clock->now()->format('U.u');
        WorkerContainer::hardStop($container->get('event_dispatcher'));

        $factory->run(
            ['async' => WorkerContainer::async($container)],
            new WorkerRunOptions(timeLimit: $modern ? 3 : 1, sleepMicroseconds: $modern ? 1_000_000 : 100_000),
        );

        $elapsed = (float) $clock->now()->format('U.u') - $start;

        if ($modern) {
            self::assertEqualsWithDelta(3.0, $elapsed, 0.001);
        } else {
            self::assertGreaterThanOrEqual(1.0, $elapsed);
            self::assertLessThan(5.0, $elapsed);
        }
    }

    #[Test]
    public function itStopsOnTheMemoryLimit(): void
    {
        $container = WorkerContainer::build();
        $container->get('messenger.bus.default')->dispatch(new WorkerJob('a'));
        $container->get('messenger.bus.default')->dispatch(new WorkerJob('b'));

        WorkerContainer::factory($container)->run(
            ['async' => WorkerContainer::async($container)],
            new WorkerRunOptions(memoryLimit: 1, sleepMicroseconds: 0),
        );

        // The listener runs after the first handled message and stops the worker.
        self::assertSame(['a'], WorkerJobHandler::$attempts);
    }

    #[Test]
    public function itStopsWhenIdle(): void
    {
        $container = WorkerContainer::build();
        $container->get('messenger.bus.default')->dispatch(new WorkerJob('a'));
        $container->get('messenger.bus.default')->dispatch(new WorkerJob('b'));
        $async = WorkerContainer::async($container);

        WorkerContainer::factory($container)->run(
            ['async' => $async],
            new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0),
        );

        self::assertSame(['a', 'b'], WorkerJobHandler::$attempts);
        self::assertCount(2, $async->getAcknowledged());
    }

    #[Test]
    public function aMessageIsRetriedMaxRetriesTimesAndThenReachesTheFailureTransport(): void
    {
        $container = WorkerContainer::build(maxRetries: 5);
        $container->get('messenger.bus.default')->dispatch(new WorkerJob('fail'));

        WorkerContainer::factory($container)->run(
            ['async' => WorkerContainer::async($container)],
            new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0),
        );

        // One first attempt and five redeliveries.
        self::assertCount(6, WorkerJobHandler::$attempts);

        $failed = WorkerContainer::failed($container)->getSent();
        self::assertCount(1, $failed);
        self::assertInstanceOf(ErrorDetailsStamp::class, $failed[0]->last(ErrorDetailsStamp::class));
    }

    #[Test]
    public function anUnrecoverableExceptionIsNotRetried(): void
    {
        $container = WorkerContainer::build(maxRetries: 5);
        $container->get('messenger.bus.default')->dispatch(new WorkerJob('unrecoverable'));

        WorkerContainer::factory($container)->run(
            ['async' => WorkerContainer::async($container)],
            new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0),
        );

        self::assertSame(['unrecoverable'], WorkerJobHandler::$attempts);
        self::assertCount(1, WorkerContainer::failed($container)->getSent());
    }

    #[Test]
    public function aResetInterfaceServiceIsResetBetweenMessages(): void
    {
        $container = WorkerContainer::build();
        $counter = $container->get(ResettableCounter::class);
        $bus = $container->get('messenger.bus.default');
        $bus->dispatch(new WorkerJob('a'));
        $bus->dispatch(new WorkerJob('b'));

        WorkerContainer::factory($container)->run(
            ['async' => WorkerContainer::async($container)],
            new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0),
        );

        // One reset per handled message, one more when the worker stops.
        self::assertSame(3, $counter->resets);
    }

    #[Test]
    public function receiversAreResolvedFromTheLocatorByName(): void
    {
        $container = WorkerContainer::build();
        $factory = WorkerContainer::factory($container);

        $receivers = $factory->receivers('async');

        self::assertSame(['async'], array_keys($receivers));
        self::assertSame(WorkerContainer::async($container), $receivers['async']);

        $this->expectException(LogicException::class);
        $factory->receivers('nope');
    }

    #[Test]
    public function aWorkerNeedsAReceiver(): void
    {
        $factory = WorkerContainer::factory(WorkerContainer::build());

        $this->expectException(LogicException::class);
        $factory->run([], new WorkerRunOptions(stopWhenIdle: true));
    }
}
