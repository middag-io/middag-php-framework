<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Event;

use Middag\Framework\Exception\MiddagLifecycleViolationException;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Container\KernelPasses;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * `HostKernelInterface::dispatch()` as a host kernel implements it, with
 * `EventDispatcherRegistrar::resolve()`: the same event object comes back, a
 * listener exception is not wrapped, an explicit event name is honoured, a
 * stopped event skips the later listeners, and a container without the dispatcher
 * fails loudly naming the registrar.
 *
 * @internal
 */
#[CoversClass(EventDispatcherRegistrar::class)]
final class KernelDispatchTest extends TestCase
{
    #[Test]
    public function withoutTheRegistrarDispatchFailsNamingIt(): void
    {
        $container = new ContainerBuilder();
        $container->compile();

        $this->expectException(MiddagLifecycleViolationException::class);
        $this->expectExceptionMessage(EventDispatcherRegistrar::class . '::register()');
        EventDispatcherRegistrar::resolve($container)->dispatch(new Dispatched());
    }

    #[Test]
    public function dispatchReturnsTheSameEventObject(): void
    {
        $container = $this->container();
        $event = new Dispatched();

        self::assertSame($event, EventDispatcherRegistrar::resolve($container)->dispatch($event));
        self::assertTrue($event->seen);
    }

    #[Test]
    public function aListenerExceptionReachesTheCallerUnwrapped(): void
    {
        $container = $this->container();

        $this->expectException(ListenerFailure::class);
        EventDispatcherRegistrar::resolve($container)->dispatch(new Exploding());
    }

    #[Test]
    public function anExplicitEventNameIsHonoured(): void
    {
        $container = $this->container();
        $event = new Dispatched();

        EventDispatcherRegistrar::resolve($container)->dispatch($event, 'app.named');

        self::assertFalse($event->seen, 'the class-named listener does not run');
        self::assertTrue($event->named);
    }

    #[Test]
    public function aStoppedEventSkipsTheLowerPriorityListeners(): void
    {
        $container = $this->container();
        $event = new Stoppable();

        EventDispatcherRegistrar::resolve($container)->dispatch($event);

        self::assertSame(['stopper'], $event->calls);
        self::assertTrue($event->isPropagationStopped());
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(DispatchListener::class, DispatchListener::class)->setAutoconfigured(true);
        KernelPasses::register($container);
        $container->compile();

        return $container;
    }
}

/**
 * @internal
 */
final class Dispatched
{
    public bool $seen = false;

    public bool $named = false;
}

/**
 * @internal
 */
final class Stoppable extends Event
{
    /** @var list<string> */
    public array $calls = [];
}

/**
 * @internal
 */
final class Exploding {}

/**
 * @internal
 */
final class ListenerFailure extends RuntimeException {}

/**
 * @internal
 */
final class DispatchListener
{
    #[AsEventListener]
    public function onDispatched(Dispatched $event): void
    {
        $event->seen = true;
    }

    #[AsEventListener(event: 'app.named')]
    public function onNamed(Dispatched $event): void
    {
        $event->named = true;
    }

    #[AsEventListener(priority: 10)]
    public function stop(Stoppable $event): void
    {
        $event->calls[] = 'stopper';
        $event->stopPropagation();
    }

    #[AsEventListener(priority: -10)]
    public function afterStop(Stoppable $event): void
    {
        $event->calls[] = 'after';
    }

    #[AsEventListener]
    public function onExploding(Exploding $event): never
    {
        throw new ListenerFailure('listener failed');
    }
}
