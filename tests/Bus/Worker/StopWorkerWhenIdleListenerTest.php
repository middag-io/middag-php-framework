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
use Middag\Framework\Bus\Worker\StopWorkerWhenIdleListener;
use Middag\Framework\Tests\Bus\Worker\Support\WorkerContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

/**
 * The idle listener stops on `isWorkerIdle()` and nothing else, and the worker
 * skips its sleep after that (FW-008, The worker).
 *
 * @internal
 */
#[CoversClass(StopWorkerWhenIdleListener::class)]
final class StopWorkerWhenIdleListenerTest extends TestCase
{
    #[Test]
    public function itStopsTheWorkerWhenTheRoundWasIdle(): void
    {
        $worker = new Worker([], new MessageBus());

        (new StopWorkerWhenIdleListener())->onWorkerRunning(new WorkerRunningEvent($worker, true));

        self::assertTrue((new ReflectionProperty(Worker::class, 'shouldStop'))->getValue($worker));
    }

    #[Test]
    public function itDoesNotStopTheWorkerAfterAHandledMessage(): void
    {
        $worker = new Worker([], new MessageBus());

        (new StopWorkerWhenIdleListener())->onWorkerRunning(new WorkerRunningEvent($worker, false));

        self::assertFalse((new ReflectionProperty(Worker::class, 'shouldStop'))->getValue($worker));
    }

    #[Test]
    public function itSubscribesToTheWorkerRunningEventOnly(): void
    {
        self::assertSame(
            [WorkerRunningEvent::class => 'onWorkerRunning'],
            StopWorkerWhenIdleListener::getSubscribedEvents(),
        );
    }

    #[Test]
    public function theWorkerSkipsItsSleepAfterTheStop(): void
    {
        // Symfony's own behaviour: after a stop on the idle event the worker skips its sleep. The messenger 7.4.0 Worker has no such check.
        $source = (string) file_get_contents((new ReflectionClass(Worker::class))->getFileName());

        if (preg_match('/WorkerRunningEvent\(\$this, true\)\);\s*if \(\$this->shouldStop\)/', $source) !== 1) {
            self::markTestSkipped('The installed symfony/messenger Worker (' . InstalledVersions::getVersion('symfony/messenger') . ') sleeps after a stop requested on the idle event; only later 7.4.x and 8.x skip the sleep.');
        }

        $clock = new MockClock();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerWhenIdleListener());
        WorkerContainer::hardStop($dispatcher);

        $start = $clock->now();

        (new Worker(['async' => new InMemoryTransport()], new MessageBus(), $dispatcher, null, null, $clock))
            ->run(['sleep' => 5_000_000]);

        self::assertSame(0.0, (float) $clock->now()->format('U.u') - (float) $start->format('U.u'));
    }
}
