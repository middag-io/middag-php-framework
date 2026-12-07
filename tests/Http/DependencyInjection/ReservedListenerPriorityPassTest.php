<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\DependencyInjection {
    use AdapterFixture\ForeignControllerListener;
    use AdapterFixture\ForeignControllerSubscriber;
    use AdapterFixture\ForeignTypedListener;
    use LogicException;
    use Middag\Framework\Http\DependencyInjection\ReservedListenerPriorityPass;
    use Middag\Framework\Http\EventListener\ControllerLifecycleListener;
    use Middag\FrameworkX\NeighbourControllerListener;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\Test;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\DependencyInjection\Compiler\PassConfig;
    use Symfony\Component\DependencyInjection\ContainerBuilder;
    use Symfony\Component\DependencyInjection\Definition;
    use Symfony\Component\EventDispatcher\DependencyInjection\AddEventAliasesPass;
    use Symfony\Component\EventDispatcher\DependencyInjection\RegisterListenersPass;
    use Symfony\Component\EventDispatcher\EventDispatcher;
    use Symfony\Component\HttpKernel\Event\ControllerEvent;
    use Symfony\Component\HttpKernel\KernelEvents;

    /**
     * A listener outside `Middag\Framework\` at priority 64 or above on
     * `kernel.controller` fails the compile, naming the service id and the
     * priority. The pass reads the `addListener` calls `RegisterListenersPass`
     * wrote, so a typed listener and a tagged subscriber are seen too.
     *
     * @internal
     */
    #[CoversClass(ReservedListenerPriorityPass::class)]
    final class ReservedListenerPriorityPassTest extends TestCase
    {
        #[Test]
        public function aForeignListenerAtThePriorityLimitFailsTheCompile(): void
        {
            $container = $this->container();
            $container->register('adapter.listener', ForeignControllerListener::class)
                ->addTag('kernel.event_listener', ['event' => KernelEvents::CONTROLLER, 'method' => 'onController', 'priority' => 64]);

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('"adapter.listener"');
            $this->expectExceptionMessage('priority 64');

            $container->compile();
        }

        #[Test]
        public function aForeignListenerAboveTheLimitFails(): void
        {
            $container = $this->container();
            $container->register('adapter.listener', ForeignControllerListener::class)
                ->addTag('kernel.event_listener', ['event' => KernelEvents::CONTROLLER, 'method' => 'onController', 'priority' => 128]);

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('priority 128');

            $container->compile();
        }

        #[Test]
        public function aTypedListenerWithNoEventAttributeIsReadAsKernelController(): void
        {
            $container = $this->container();
            $container->register('adapter.typed', ForeignTypedListener::class)
                ->addTag('kernel.event_listener', ['method' => 'onController', 'priority' => 100]);

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('"adapter.typed"');

            $container->compile();
        }

        #[Test]
        public function aTaggedForeignSubscriberIsSeen(): void
        {
            $container = $this->container();
            $container->register('adapter.subscriber', ForeignControllerSubscriber::class)->addTag('kernel.event_subscriber');

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('"adapter.subscriber"');

            $container->compile();
        }

        #[Test]
        public function aForeignListenerBelowTheLimitCompiles(): void
        {
            $container = $this->container();
            $container->register('adapter.listener', ForeignControllerListener::class)
                ->addTag('kernel.event_listener', ['event' => KernelEvents::CONTROLLER, 'method' => 'onController', 'priority' => 63]);

            $container->compile();

            self::assertTrue($container->isCompiled());
        }

        #[Test]
        public function aForeignListenerOnAnotherEventAtAHighPriorityCompiles(): void
        {
            $container = $this->container();
            $container->register('adapter.listener', ForeignControllerListener::class)
                ->addTag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onRequest', 'priority' => 250]);

            $container->compile();

            self::assertTrue($container->isCompiled());
        }

        #[Test]
        public function aFrameworkListenerMayUseTheReservedRange(): void
        {
            $container = $this->container();
            $container->register('framework.listener', ControllerLifecycleListener::class)
                ->addTag('kernel.event_listener', ['event' => KernelEvents::CONTROLLER, 'priority' => 128]);

            $container->compile();

            self::assertTrue($container->isCompiled());
        }

        #[Test]
        public function aListenerInANeighbouringNamespaceIsForeign(): void
        {
            $container = $this->container();
            $container->register('neighbour.listener', NeighbourControllerListener::class)
                ->addTag('kernel.event_listener', ['event' => KernelEvents::CONTROLLER, 'method' => 'onController', 'priority' => 100]);

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('"neighbour.listener"');

            $container->compile();
        }

        #[Test]
        public function aListenerWithNoServiceIdAtAReservedPriorityFails(): void
        {
            $container = new ContainerBuilder();
            $container->register('event_dispatcher', EventDispatcher::class)
                ->addMethodCall('addListener', [KernelEvents::CONTROLLER, [new Definition(ForeignControllerListener::class), 'onController'], 100]);
            $container->addCompilerPass(new ReservedListenerPriorityPass(), PassConfig::TYPE_BEFORE_REMOVING, -10);

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('no service id');
            $this->expectExceptionMessage('"kernel.controller"');
            $this->expectExceptionMessage('priority 100');

            $container->compile();
        }

        #[Test]
        public function aContainerWithoutADispatcherIsLeftAlone(): void
        {
            $container = new ContainerBuilder();
            $container->addCompilerPass(new ReservedListenerPriorityPass(), PassConfig::TYPE_BEFORE_REMOVING, -10);
            $container->compile();

            self::assertTrue($container->isCompiled());
        }

        private function container(): ContainerBuilder
        {
            $container = new ContainerBuilder();
            $container->register('event_dispatcher', EventDispatcher::class)->setPublic(true);

            $container->addCompilerPass(new AddEventAliasesPass([ControllerEvent::class => KernelEvents::CONTROLLER]));
            $container->addCompilerPass(new RegisterListenersPass(), PassConfig::TYPE_BEFORE_REMOVING);
            $container->addCompilerPass(new ReservedListenerPriorityPass(), PassConfig::TYPE_BEFORE_REMOVING, -10);

            return $container;
        }
    }
}

// Fixtures outside the framework namespace: the pass trusts `Middag\Framework\`.

namespace AdapterFixture {
    use Symfony\Component\EventDispatcher\EventSubscriberInterface;
    use Symfony\Component\HttpKernel\Event\ControllerEvent;
    use Symfony\Component\HttpKernel\Event\RequestEvent;
    use Symfony\Component\HttpKernel\KernelEvents;

    /**
     * @internal
     */
    final class ForeignControllerListener
    {
        public function onController(ControllerEvent $event): void {}

        public function onRequest(RequestEvent $event): void {}
    }

    /**
     * @internal
     */
    final class ForeignTypedListener
    {
        public function onController(ControllerEvent $event): void {}
    }

    /**
     * @internal
     */
    final class ForeignControllerSubscriber implements EventSubscriberInterface
    {
        public static function getSubscribedEvents(): array
        {
            return [KernelEvents::CONTROLLER => ['onController', 90]];
        }

        public function onController(ControllerEvent $event): void {}
    }
}

// A namespace that only starts with the same letters as the framework's: the
// pass matches `Middag\Framework\` with its separator, so this one is foreign.

namespace Middag\FrameworkX {
    use Symfony\Component\HttpKernel\Event\ControllerEvent;

    /**
     * @internal
     */
    final class NeighbourControllerListener
    {
        public function onController(ControllerEvent $event): void {}
    }
}
