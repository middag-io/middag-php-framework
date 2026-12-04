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

use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\MessageBusFactory;
use Middag\Framework\Bus\Worker\WorkerFactory;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Middag\Framework\Tests\Bus\Worker\Fixture\WorkerJob;
use Middag\Framework\Tests\Bus\Worker\Fixture\WorkerJobHandler;
use Middag\Framework\Tests\Bus\Worker\Support\WorkerContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\EventListener\ResetMemoryUsageListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnCustomStopExceptionListener;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * FrameworkBundle's `StopWorkerOnCustomStopExceptionListener` and
 * `ResetMemoryUsageListener` are defined under its ids with the
 * `kernel.event_subscriber` tag, and {@see WorkerFactory} gives every run its own
 * copy, also on a dispatcher that has no container (FW-008, The worker).
 *
 * @internal
 */
#[CoversClass(WorkerFactory::class)]
#[CoversClass(MessengerDefinitions::class)]
final class WorkerOfficialListenersTest extends TestCase
{
    #[Test]
    public function theDefinitionsCarryTheOfficialListenersUnderFrameworkBundlesIds(): void
    {
        $container = WorkerContainer::build();

        foreach ([
            'messenger.listener.stop_worker_on_stop_exception_listener' => StopWorkerOnCustomStopExceptionListener::class,
            'messenger.listener.reset_memory_usage' => ResetMemoryUsageListener::class,
        ] as $id => $class) {
            self::assertTrue($container->hasDefinition($id), $id);
            self::assertSame($class, $container->getDefinition($id)->getClass());
            self::assertTrue($container->getDefinition($id)->hasTag('kernel.event_subscriber'), $id);
        }
    }

    #[Test]
    public function theMemoryResetListenerIsWiredOnTheSharedDispatcher(): void
    {
        $container = WorkerContainer::build();
        $listeners = $container->get('event_dispatcher')->getListeners(WorkerMessageReceivedEvent::class);

        $classes = array_map(static fn (mixed $listener): string => is_array($listener) ? $listener[0]::class : 'closure', $listeners);

        self::assertContains(ResetMemoryUsageListener::class, $classes);
    }

    #[Test]
    public function aHandlerThatThrowsAStopWorkerExceptionStopsTheWorker(): void
    {
        $container = WorkerContainer::build();
        $bus = $container->get('messenger.bus.default');

        foreach (['a', 'stop', 'never'] as $value) {
            $bus->dispatch(new WorkerJob($value));
        }

        WorkerContainer::hardStop($container->get('event_dispatcher'));
        WorkerContainer::factory($container)->run(
            ['async' => WorkerContainer::async($container)],
            new WorkerRunOptions(sleepMicroseconds: 0),
        );

        self::assertSame(['a', 'stop'], WorkerJobHandler::$attempts, 'the worker stopped after the stop exception');
    }

    #[Test]
    public function aStopInOneRunDoesNotStopTheNextRunOnTheSameContainer(): void
    {
        $container = WorkerContainer::build();
        $bus = $container->get('messenger.bus.default');
        $factory = WorkerContainer::factory($container);
        $receivers = ['async' => WorkerContainer::async($container)];

        foreach (['stop', 'b', 'c'] as $value) {
            $bus->dispatch(new WorkerJob($value));
        }

        $factory->run($receivers, new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0));
        self::assertSame(['stop'], WorkerJobHandler::$attempts);

        // The listener of the tagged definition keeps its flag for good; the factory detached it for the run.
        // The failed 'stop' message was retried (queued behind b and c), so the second run handles b, c, then it again.
        $factory->run($receivers, new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0));
        self::assertSame(['stop', 'b', 'c', 'stop'], WorkerJobHandler::$attempts);
    }

    #[Test]
    public function aFactoryOverAPlainDispatcherAlsoStopsOnTheStopException(): void
    {
        WorkerJobHandler::$attempts = [];
        $dispatcher = new EventDispatcher();
        $handler = new WorkerJobHandler();
        $bus = (new MessageBusFactory())->create(
            new HandlersLocator([WorkerJob::class => [new HandlerDescriptor($handler)]]),
            null,
            $dispatcher,
        );
        $transport = new InMemoryTransport();

        foreach (['stop', 'after'] as $value) {
            $transport->send(new Envelope(new WorkerJob($value)));
        }

        WorkerContainer::hardStop($dispatcher);
        (new WorkerFactory($dispatcher, $bus))->run(['async' => $transport], new WorkerRunOptions(sleepMicroseconds: 0));

        self::assertSame(['stop'], WorkerJobHandler::$attempts);
    }

    #[Test]
    public function theFactoryAddsTheListenersPerRunAndLeavesTheDispatcherAsItWas(): void
    {
        $dispatcher = new EventDispatcher();
        $seen = [];
        $receiver = WorkerContainer::callbackReceiver(static function () use ($dispatcher, &$seen): void {
            foreach ($dispatcher->getListeners(WorkerRunningEvent::class) as $listener) {
                $seen[] = is_array($listener) ? $listener[0]::class : 'closure';
            }
        });
        $bus = (new MessageBusFactory())->create(new HandlersLocator([]), null, $dispatcher);

        (new WorkerFactory($dispatcher, $bus))->run(['async' => $receiver], new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0));

        self::assertContains(StopWorkerOnCustomStopExceptionListener::class, $seen);
        self::assertContains(ResetMemoryUsageListener::class, $seen);
        self::assertSame([], $dispatcher->getListeners(WorkerRunningEvent::class));
    }
}
