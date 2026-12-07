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

use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommand;
use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommandHandler;
use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Messenger and Worker events go through the shared `event_dispatcher` service
 * (FW-007): the send middleware holds it, the official retry and failure
 * listeners are subscribed on it, and a listener a component adds to it hears the
 * send and the worker events.
 *
 * @internal
 */
#[CoversNothing]
final class MessengerEventsSharedDispatcherTest extends TestCase
{
    protected function setUp(): void
    {
        HandlerLog::reset();
        AsyncRoutedCommandHandler::reset();
    }

    #[Test]
    public function theSendMiddlewareHoldsTheSharedDispatcher(): void
    {
        $container = $this->container();

        $middleware = null;
        $aggregate = (new ReflectionProperty(MessageBus::class, 'middlewareAggregate'))
            ->getValue($container->get('messenger.bus.default'));

        foreach ($aggregate->getIterator() as $candidate) {
            if ($candidate instanceof SendMessageMiddleware) {
                $middleware = $candidate;
            }
        }

        self::assertInstanceOf(SendMessageMiddleware::class, $middleware);
        self::assertSame(
            $container->get('event_dispatcher'),
            (new ReflectionProperty(SendMessageMiddleware::class, 'eventDispatcher'))->getValue($middleware),
        );
    }

    #[Test]
    public function aListenerOnTheSharedDispatcherHearsTheSendEvent(): void
    {
        $container = $this->container();
        $heard = [];
        $container->get('event_dispatcher')->addListener(
            SendMessageToTransportsEvent::class,
            static function (SendMessageToTransportsEvent $event) use (&$heard): void {
                $heard[] = $event->getEnvelope()->getMessage()::class;
            },
        );

        $container->get('messenger.bus.default')->dispatch(new AsyncRoutedCommand('queued'));

        self::assertSame([AsyncRoutedCommand::class], $heard);
    }

    #[Test]
    public function theOfficialListenersAreSubscribedOnTheSharedDispatcher(): void
    {
        $container = $this->container();

        $listeners = $container->get('event_dispatcher')->getListeners(WorkerMessageFailedEvent::class);

        $dispatcher = $container->get('event_dispatcher');
        $priorities = array_map(
            static fn (callable $listener): int => (int) $dispatcher->getListenerPriority(WorkerMessageFailedEvent::class, $listener),
            $listeners,
        );

        // error details (200), retry (100) and failure transport (-100)
        foreach ([200, 100, -100] as $priority) {
            self::assertContains($priority, $priorities);
        }
    }

    #[Test]
    public function aWorkerHearsAndDispatchesItsEventsOnTheSharedDispatcher(): void
    {
        $container = $this->container();
        $dispatcher = $container->get('event_dispatcher');
        $events = [];
        $dispatcher->addListener(WorkerMessageHandledEvent::class, static function () use (&$events): void {
            $events[] = 'handled';
        });
        $dispatcher->addListener(WorkerRunningEvent::class, static function () use (&$events): void {
            $events[] = 'running';
        });

        $container->get('messenger.bus.default')->dispatch(new AsyncRoutedCommand('queued'));
        $async = $container->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);

        BusContainer::drain($container, ['async' => $async]);

        self::assertSame(['queued'], AsyncRoutedCommandHandler::$handled);
        self::assertContains('handled', $events);
        self::assertContains('running', $events);
    }

    private function container(): ContainerBuilder
    {
        return BusContainer::build(
            [AsyncRoutedCommandHandler::class],
            new MessengerOptions(
                transports: [
                    'async' => new TransportOptions('in-memory://'),
                    'failed' => new TransportOptions('in-memory://'),
                ],
                failureTransport: 'failed',
            ),
        );
    }
}
