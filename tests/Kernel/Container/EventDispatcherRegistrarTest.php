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
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Container\KernelPasses;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\EventDispatcher\DependencyInjection\RegisterListenersPass;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface as ComponentEventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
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

        self::assertInstanceOf(ComponentEventDispatcherInterface::class, $dispatcher);
        self::assertInstanceOf(EventDispatcher::class, $container->get(EventDispatcherRegistrar::SERVICE_ID));

        foreach ([ComponentEventDispatcherInterface::class, EventDispatcherInterface::class, PsrEventDispatcherInterface::class] as $alias) {
            self::assertSame($dispatcher, $this->publicAlias($alias));
        }
    }

    #[Test]
    public function theServiceTagsAndTheListenerPassTypeAreSymfonys(): void
    {
        $container = new ContainerBuilder();
        EventDispatcherRegistrar::register($container);

        $definition = $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID);
        self::assertTrue($definition->hasTag('container.hot_path'));
        self::assertSame([['name' => EventDispatcherRegistrar::SERVICE_ID]], $definition->getTag('event_dispatcher.dispatcher'));

        $beforeRemoving = array_filter(
            $container->getCompilerPassConfig()->getBeforeRemovingPasses(),
            static fn (object $pass): bool => $pass instanceof RegisterListenersPass,
        );
        self::assertCount(1, $beforeRemoving, 'RegisterListenersPass runs in TYPE_BEFORE_REMOVING');

        $beforeOptimization = array_filter(
            $container->getCompilerPassConfig()->getBeforeOptimizationPasses(),
            static fn (object $pass): bool => $pass instanceof RegisterListenersPass,
        );
        self::assertSame([], $beforeOptimization);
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

        self::assertInstanceOf(EventDispatcher::class, $container->get(EventDispatcherRegistrar::SERVICE_ID));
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

    #[Test]
    public function aListenerTypedOnAKernelEventClassIsRegisteredOnItsAlias(): void
    {
        $container = $this->container(static function (ContainerBuilder $container): void {
            $container->register(ControllerListener::class, ControllerListener::class)->setAutoconfigured(true);
        });

        $dispatcher = EventDispatcherRegistrar::resolve($container);

        // The kernel's own listeners share the event; this test counts its own.
        $own = array_filter(
            $dispatcher->getListeners(KernelEvents::CONTROLLER),
            static fn (mixed $listener): bool => is_array($listener) && $listener[0] instanceof ControllerListener,
        );

        self::assertCount(1, $own, 'ControllerEvent maps to kernel.controller');
        self::assertSame([], $dispatcher->getListeners(ControllerEvent::class));
    }

    #[Test]
    public function theDispatcherIsPublicThroughTheHostEntryTagAndNothingElse(): void
    {
        $container = $this->container();

        self::assertTrue($container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->isPublic());

        foreach ([ComponentEventDispatcherInterface::class, EventDispatcherInterface::class, PsrEventDispatcherInterface::class] as $alias) {
            self::assertFalse($container->hasAlias($alias) && $container->getAlias($alias)->isPublic(), $alias . ' stays private');
        }

        $untagged = new ContainerBuilder();
        KernelPasses::register($untagged);
        $untagged->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->clearTag(HostVisibilityPass::HOST_ENTRY_TAG);
        $untagged->register('keeper', AliasProbe::class)->setPublic(true)->setArguments([new Reference(EventDispatcherInterface::class)]);
        $untagged->compile();

        self::assertFalse(
            $untagged->hasDefinition(EventDispatcherRegistrar::SERVICE_ID) && $untagged->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->isPublic(),
            'without the tag, nothing publishes it',
        );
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

/**
 * @internal
 */
final class ControllerListener
{
    #[AsEventListener]
    public function onController(ControllerEvent $event): void {}
}
