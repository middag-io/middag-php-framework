<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Tests\Kernel\Facade\Fixture\FakeGreeter;
use Middag\Framework\Tests\Kernel\Facade\Fixture\GreeterFacade;
use Middag\Framework\Tests\Kernel\Facade\Fixture\GreeterInterface;
use Middag\Framework\Tests\Kernel\Facade\Fixture\LoudGreeter;
use Middag\Framework\Tests\Kernel\Facade\Fixture\RealGreeter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The dumped container behaves as the in-memory one.
 *
 * @internal
 */
#[CoversClass(FacadeSwapPass::class)]
#[CoversClass(EventDispatcherRegistrar::class)]
final class CachedContainerParityTest extends TestCase
{
    protected function tearDown(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
    }

    #[Test]
    public function aSwapOfAnAliasAccessorAndAUserDecoratorHoldOnTheDumpedContainer(): void
    {
        $builder = new ContainerBuilder();
        $builder->register(RealGreeter::class, RealGreeter::class);
        $builder->setAlias(GreeterInterface::class, RealGreeter::class);
        $builder->register(LoudGreeter::class, LoudGreeter::class)
            ->setDecoratedService(GreeterInterface::class)
            ->setArguments([new Reference('.inner')]);
        FacadeSwapPass::register($builder, [GreeterFacade::class]);
        $builder->compile();

        $container = $this->dump($builder);
        AbstractFacade::setFacadeContainer($container);

        self::assertInstanceOf(LoudGreeter::class, $container->get(GreeterInterface::class));

        $fake = new FakeGreeter();
        GreeterFacade::swap($fake);
        self::assertSame($fake, $container->get(GreeterInterface::class));

        GreeterFacade::clearResolvedInstance();
        self::assertInstanceOf(LoudGreeter::class, $container->get(GreeterInterface::class));
    }

    #[Test]
    public function aSwapHoldsOnTheDumpedContainer(): void
    {
        $builder = new ContainerBuilder();
        $builder->register(HookManagerInterface::class, HookManager::class);
        FacadeSwapPass::register($builder, [HookFacade::class]);
        $builder->compile();

        $container = $this->dump($builder);
        AbstractFacade::setFacadeContainer($container);

        $original = $container->get(HookManagerInterface::class);
        self::assertInstanceOf(HookManager::class, $original);
        self::assertSame($original, $container->get(HookManagerInterface::class));

        $fake = new HookManager();
        HookFacade::swap($fake);
        self::assertSame($fake, $container->get(HookManagerInterface::class));
        self::assertSame($fake, HookFacade::getFacadeRoot());

        HookFacade::clearResolvedInstance();
        self::assertSame($original, $container->get(HookManagerInterface::class));
        self::assertSame($original, HookFacade::getFacadeRoot());
    }

    #[Test]
    public function theEventDispatcherAndItsListenersHoldOnTheDumpedContainer(): void
    {
        $builder = new ContainerBuilder();
        $builder->register(ParityListener::class, ParityListener::class)->setAutoconfigured(true);
        KernelPasses::register($builder);
        $builder->compile();

        $container = $this->dump($builder);
        $event = new ParityEvent();

        $dispatcher = EventDispatcherRegistrar::resolve($container);
        self::assertSame($event, $dispatcher->dispatch($event));
        self::assertTrue($event->seen);
        self::assertSame($dispatcher, $container->get(EventDispatcherRegistrar::SERVICE_ID));
    }

    private function dump(ContainerBuilder $builder): Container
    {
        $class = 'MiddagSwapParity' . bin2hex(random_bytes(6));
        $code = (new PhpDumper($builder))->dump(['class' => $class]);
        self::assertIsString($code);
        eval('?>' . $code);

        $container = new $class();
        self::assertInstanceOf(Container::class, $container);

        return $container;
    }
}

/**
 * @internal
 */
final class ParityEvent
{
    public bool $seen = false;
}

/**
 * @internal
 */
final class ParityListener
{
    #[AsEventListener]
    public function onParity(ParityEvent $event): void
    {
        $event->seen = true;
    }
}
