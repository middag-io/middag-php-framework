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
use Middag\Framework\Tests\Bus\Worker\Fixture\WorkerJob;
use Middag\Framework\Tests\Bus\Worker\Fixture\WorkerJobHandler;
use Middag\Framework\Tests\Bus\Worker\Support\WorkerContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;

/**
 * Every call builds a new Worker, and the per-run listeners leave the shared
 * dispatcher with the run, also when it throws (FW-008, The worker).
 *
 * @internal
 */
#[CoversClass(WorkerFactory::class)]
final class WorkerFactoryIsolationTest extends TestCase
{
    #[Test]
    public function everyCallBuildsANewWorker(): void
    {
        $container = WorkerContainer::build();
        $factory = WorkerContainer::factory($container);
        $receivers = ['async' => WorkerContainer::async($container)];
        $options = new WorkerRunOptions(stopWhenIdle: true);

        self::assertNotSame($factory->create($receivers, $options), $factory->create($receivers, $options));
    }

    #[Test]
    public function perRunListenersAreRemovedAfterTheRun(): void
    {
        $container = WorkerContainer::build();
        $dispatcher = $container->get('event_dispatcher');
        $before = $this->listenerSnapshot($dispatcher);

        WorkerContainer::factory($container)->run(
            ['async' => WorkerContainer::async($container)],
            new WorkerRunOptions(messageLimit: 1, memoryLimit: 1_000_000_000, failureLimit: 1, stopWhenIdle: true, sleepMicroseconds: 0),
        );

        self::assertSame($before, $this->listenerSnapshot($dispatcher));
    }

    #[Test]
    public function perRunListenersAreRemovedWhenTheRunThrows(): void
    {
        $container = WorkerContainer::build();
        $dispatcher = $container->get('event_dispatcher');
        $before = $this->listenerSnapshot($dispatcher);
        $during = [];
        $receiver = WorkerContainer::callbackReceiver(function () use ($dispatcher, &$during): never {
            $during = $this->listenerSnapshot($dispatcher);

            throw new RuntimeException('receiver down');
        });

        try {
            WorkerContainer::factory($container)->run(
                ['async' => $receiver],
                new WorkerRunOptions(messageLimit: 1, stopWhenIdle: true, sleepMicroseconds: 0),
            );
            self::fail('The receiver exception must propagate.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('receiver down', $runtimeException->getMessage());
        }

        self::assertNotSame($before, $during, 'the per-run listeners were in place during the run');
        self::assertSame($before, $this->listenerSnapshot($dispatcher));
    }

    #[Test]
    public function aStoppedRunDoesNotStopTheNextOne(): void
    {
        $container = WorkerContainer::build();
        $factory = WorkerContainer::factory($container);
        $bus = $container->get('messenger.bus.default');
        $receivers = ['async' => WorkerContainer::async($container)];

        foreach (['a', 'b', 'c', 'd'] as $value) {
            $bus->dispatch(new WorkerJob($value));
        }

        $factory->run($receivers, new WorkerRunOptions(messageLimit: 2, sleepMicroseconds: 0));
        self::assertSame(['a', 'b'], WorkerJobHandler::$attempts);

        // A reused Worker would still be stopped, and a reused counter would stop at once.
        $factory->run($receivers, new WorkerRunOptions(messageLimit: 2, sleepMicroseconds: 0));
        self::assertSame(['a', 'b', 'c', 'd'], WorkerJobHandler::$attempts);
    }

    /**
     * @return array<string, list<string>>
     */
    private function listenerSnapshot(EventDispatcherInterface $dispatcher): array
    {
        $snapshot = [];

        foreach ([WorkerRunningEvent::class, WorkerStoppedEvent::class, WorkerMessageFailedEvent::class] as $event) {
            $names = array_map(
                static fn (callable $listener): string => is_array($listener) ? $listener[0]::class . '::' . $listener[1] : 'closure',
                $dispatcher->getListeners($event),
            );
            // A listener the factory detaches and restores (per-run state) may move among those of its own priority: compare the set.
            sort($names);
            $snapshot[$event] = $names;
        }

        return $snapshot;
    }
}
