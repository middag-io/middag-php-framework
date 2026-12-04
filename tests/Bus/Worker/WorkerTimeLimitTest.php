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

use Middag\Framework\Bus\Worker\WorkerFactory;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Middag\Framework\Tests\Bus\Worker\Support\WorkerContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\EventListener\ResetServicesListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnTimeLimitListener;

/**
 * The time limit is the `time_limit` option of `Worker::run()`; the deprecated
 * `StopWorkerOnTimeLimitListener` is never loaded (FW-008, The worker).
 *
 * Only the installed Symfony line runs here. `Worker::run()` has the option on
 * 7.4 and 8.1 alike, and the factory does not branch on the line.
 *
 * @internal
 */
#[CoversClass(WorkerFactory::class)]
#[CoversClass(WorkerRunOptions::class)]
final class WorkerTimeLimitTest extends TestCase
{
    #[Test]
    public function theTimeLimitIsAWorkerRunOption(): void
    {
        self::assertSame(
            ['sleep' => 250_000, 'time_limit' => 7],
            (new WorkerRunOptions(timeLimit: 7, sleepMicroseconds: 250_000))->toRunOptions(),
        );
        self::assertSame(
            ['sleep' => 1_000_000, 'time_limit' => null],
            (new WorkerRunOptions())->toRunOptions(),
        );
    }

    #[Test]
    public function theRunEndsAtTheLimitWithoutAnyTimeLimitListener(): void
    {
        $container = WorkerContainer::build();
        $dispatcher = $container->get('event_dispatcher');
        $clock = new MockClock();
        $factory = new WorkerFactory($dispatcher, $container->get('messenger.bus.default'), $container->get('messenger.listener.reset_services'), clock: $clock);
        $start = (float) $clock->now()->format('U.u');
        $classes = [];
        $receiver = WorkerContainer::callbackReceiver(static function () use ($dispatcher, &$classes): void {
            foreach ($dispatcher->getListeners(WorkerRunningEvent::class) as $listener) {
                $classes[] = is_array($listener) ? $listener[0]::class : 'closure';
            }
        });

        $factory->run(['async' => $receiver], new WorkerRunOptions(timeLimit: 2, sleepMicroseconds: 500_000));

        self::assertEqualsWithDelta(2.0, (float) $clock->now()->format('U.u') - $start, 0.001);
        self::assertContains(ResetServicesListener::class, $classes, 'the listeners of the run were in place');
        self::assertNotContains(StopWorkerOnTimeLimitListener::class, $classes);
    }

    #[Test]
    public function noTimeLimitMeansTheRunEndsOnlyByAnotherStop(): void
    {
        $container = WorkerContainer::build();
        $clock = new MockClock();
        $factory = new WorkerFactory($dispatcher = $container->get('event_dispatcher'), $container->get('messenger.bus.default'), clock: $clock);
        $receiver = WorkerContainer::callbackReceiver(static function (int $gets): void {});
        $rounds = 0;
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use (&$rounds): void {
            if (++$rounds === 5) {
                $event->getWorker()->stop();
            }
        });

        $factory->run(['async' => $receiver], new WorkerRunOptions(sleepMicroseconds: 1_000_000));

        self::assertSame(5, $rounds);
    }
}
