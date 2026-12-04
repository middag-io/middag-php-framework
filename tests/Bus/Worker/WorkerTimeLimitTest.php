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
use Middag\Framework\Bus\Worker\WorkerFactory;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Middag\Framework\Tests\Bus\Worker\Support\WorkerContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\EventListener\ResetServicesListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnTimeLimitListener;

/**
 * The time limit is Symfony's `StopWorkerOnTimeLimitListener` on 7.x (7.4.0 has
 * no `time_limit` run option) and the `time_limit` option of `Worker::run()` on
 * 8.x, where the listener is deprecated (FW-008, The worker). The branch is on
 * the installed Messenger major; each test asserts the mechanism of its line.
 *
 * @internal
 */
#[CoversClass(WorkerFactory::class)]
#[CoversClass(WorkerRunOptions::class)]
final class WorkerTimeLimitTest extends TestCase
{
    #[Test]
    public function theRunOptionsCarryTheLimitForTheLineThatUsesIt(): void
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
    public function theRunEndsAtTheLimitByTheMechanismOfTheInstalledLine(): void
    {
        $container = WorkerContainer::build();
        $dispatcher = $container->get('event_dispatcher');
        $modern = $this->messengerIsEightOrNewer();
        // 7.x: Symfony's listener reads the real clock, so the run is real and short. 8.x: the Worker reads the injected clock.
        $clock = $modern ? new MockClock() : new Clock();
        $factory = new WorkerFactory($dispatcher, $container->get('messenger.bus.default'), $container->get('messenger.listener.reset_services'), clock: $clock);
        $start = microtime(true);
        $mockStart = (float) $clock->now()->format('U.u');
        WorkerContainer::hardStop($dispatcher);
        $classes = [];
        $receiver = WorkerContainer::callbackReceiver(static function () use ($dispatcher, &$classes): void {
            foreach ($dispatcher->getListeners(WorkerRunningEvent::class) as $listener) {
                $classes[] = is_array($listener) ? $listener[0]::class : 'closure';
            }
        });

        $factory->run(['async' => $receiver], new WorkerRunOptions(timeLimit: $modern ? 2 : 1, sleepMicroseconds: $modern ? 500_000 : 100_000));

        self::assertContains(ResetServicesListener::class, $classes, 'the listeners of the run were in place');

        if ($modern) {
            self::assertEqualsWithDelta(2.0, (float) $clock->now()->format('U.u') - $mockStart, 0.001);
            self::assertNotContains(StopWorkerOnTimeLimitListener::class, $classes, 'the listener is deprecated on 8.x and never loaded');
        } else {
            self::assertContains(StopWorkerOnTimeLimitListener::class, $classes);
            self::assertGreaterThanOrEqual(1.0, microtime(true) - $start);
            self::assertLessThan(5.0, microtime(true) - $start);
        }
    }

    #[Test]
    public function noTimeLimitMeansTheRunEndsOnlyByAnotherStop(): void
    {
        $container = WorkerContainer::build();
        $clock = new MockClock();
        $factory = new WorkerFactory($dispatcher = $container->get('event_dispatcher'), $container->get('messenger.bus.default'), clock: $clock);
        $receiver = WorkerContainer::callbackReceiver(static function (int $gets): void {});
        $rounds = 0;
        WorkerContainer::hardStop($dispatcher);
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use (&$rounds): void {
            if (++$rounds === 5) {
                $event->getWorker()->stop();
            }
        });

        $factory->run(['async' => $receiver], new WorkerRunOptions(sleepMicroseconds: 1_000_000));

        self::assertSame(5, $rounds);
    }

    private function messengerIsEightOrNewer(): bool
    {
        $version = InstalledVersions::getVersion('symfony/messenger');

        return $version !== null && version_compare($version, '8.0.0.0', '>=');
    }
}
