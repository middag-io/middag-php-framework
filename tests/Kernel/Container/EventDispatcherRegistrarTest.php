<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Container;

use LogicException;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Container\KernelPasses;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface as ComponentEventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The registrar wires Symfony's event dispatcher on a raw `ContainerBuilder`,
 * with the listener order and priorities of Symfony's
 * `Symfony\Component\EventDispatcher\Tests\DependencyInjection\RegisterListenersPassTest`:
 * a higher priority runs first, the default is 0.
 *
 * @internal
 */
#[CoversClass(EventDispatcherRegistrar::class)]
#[CoversClass(KernelPasses::class)]
final class EventDispatcherRegistrarTest extends TestCase
{
    private ?ContainerBuilder $last = null;

    #[Test]
    public function theThreeAliasesResolveTheSameDispatcher(): void
    {
        $container = $this->container();
        $dispatcher = EventDispatcherRegistrar::resolve($container);

        self::assertInstanceOf(EventDispatcher::class, $dispatcher);
        $container->setAlias('t.component', ComponentEventDispatcherInterface::class);

        foreach ([ComponentEventDispatcherInterface::class, EventDispatcherInterface::class, PsrEventDispatcherInterface::class] as $alias) {
            self::assertSame($dispatcher, $this->publicAlias($alias));
        }
    }

    #[Test]
    public function anAsEventListenerAndASubscriberReceiveTheEventInPriorityOrder(): void
    {
        Recorder::$calls = [];
        $container = $this->container(static function (ContainerBuilder $container): void {
            $container->register(LowListener::class, LowListener::class)->setAutoconfigured(true);
            $container->register(HighListener::class, HighListener::class)->setAutoconfigured(true);
            $container->register(Subscriber::class, Subscriber::class)->setAutoconfigured(true);
        });

        $event = new Ping();
        self::assertSame($event, EventDispatcherRegistrar::resolve($container)->dispatch($event));
        self::assertSame(['high', 'subscriber', 'low'], Recorder::$calls);
    }

    #[Test]
    public function aSecondRegistrationOnTheSameBuilderDoesNothing(): void
    {
        $container = new ContainerBuilder();
        EventDispatcherRegistrar::register($container);
        EventDispatcherRegistrar::register($container);
        KernelPasses::register($container);
        $container->compile();

        self::assertInstanceOf(EventDispatcher::class, EventDispatcherRegistrar::resolve($container));
    }

    #[Test]
    public function anotherDispatcherIsRefused(): void
    {
        $container = new ContainerBuilder();
        $container->register('event_dispatcher', EventDispatcher::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('second event dispatcher');
        EventDispatcherRegistrar::register($container);
    }

    /**
     * @param null|callable(ContainerBuilder): void $configure
     */
    private function container(?callable $configure = null): ContainerBuilder
    {
        $container = new ContainerBuilder();

        if ($configure !== null) {
            $configure($container);
        }

        foreach ([ComponentEventDispatcherInterface::class, EventDispatcherInterface::class, PsrEventDispatcherInterface::class] as $i => $alias) {
            $container->register('probe.' . $i, AliasProbe::class)->setPublic(true)->setArguments([new Reference($alias)]);
        }

        KernelPasses::register($container);
        $container->compile();
        $this->last = $container;

        return $container;
    }

    private function publicAlias(string $alias): object
    {
        $index = array_search($alias, [ComponentEventDispatcherInterface::class, EventDispatcherInterface::class, PsrEventDispatcherInterface::class], true);
        self::assertIsInt($index);
        self::assertInstanceOf(ContainerBuilder::class, $this->last);
        $probe = $this->last->get('probe.' . $index);
        self::assertInstanceOf(AliasProbe::class, $probe);

        return $probe->dispatcher;
    }
}

/**
 * @internal
 */
final readonly class AliasProbe
{
    public function __construct(
        public object $dispatcher,
    ) {}
}

/**
 * @internal
 */
final class Ping {}

/**
 * @internal
 */
final class Recorder
{
    /** @var list<string> */
    public static array $calls = [];
}

/**
 * @internal
 */
final class LowListener
{
    #[AsEventListener(priority: -10)]
    public function onPing(Ping $event): void
    {
        Recorder::$calls[] = 'low';
    }
}

/**
 * @internal
 */
final class HighListener
{
    #[AsEventListener(priority: 10)]
    public function onPing(Ping $event): void
    {
        Recorder::$calls[] = 'high';
    }
}

/**
 * @internal
 */
final class Subscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [Ping::class => 'onPing'];
    }

    public function onPing(Ping $event): void
    {
        Recorder::$calls[] = 'subscriber';
    }
}
