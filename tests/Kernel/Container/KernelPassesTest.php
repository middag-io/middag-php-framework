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

use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\Manager\HookManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\DependencyInjection\RegisterListenersPass;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * A `ContainerBuilder` a host builds by hand gets, from one
 * `KernelPasses::register()` call, the same framework passes as the one
 * `ContainerFactory` builds: the facade swap, the visibility pass and the
 * event dispatcher.
 *
 * @internal
 */
#[CoversClass(KernelPasses::class)]
final class KernelPassesTest extends TestCase
{
    protected function tearDown(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
    }

    #[Test]
    public function aHostBuiltBuilderGetsTheSamePasses(): void
    {
        $container = new ContainerBuilder();
        $container->register(HookManagerInterface::class, HookManager::class);
        KernelPasses::register($container, [HookFacade::class]);

        $passes = array_map(
            static fn (object $pass): string => $pass::class,
            [
                ...$container->getCompilerPassConfig()->getBeforeOptimizationPasses(),
                ...$container->getCompilerPassConfig()->getBeforeRemovingPasses(),
            ],
        );

        self::assertContains(FacadeSwapPass::class, $passes);
        self::assertContains(HostVisibilityPass::class, $passes);
        self::assertContains(RegisterListenersPass::class, $passes);
        self::assertTrue($container->hasParameter(EventDispatcherRegistrar::REGISTERED_PARAMETER));

        $container->compile();
        AbstractFacade::setFacadeContainer($container);

        $fake = new HookManager();
        HookFacade::swap($fake);

        self::assertSame($fake, $container->get(HookManagerInterface::class), 'the swap reaches the accessor id');
        self::assertInstanceOf(EventDispatcherInterface::class, EventDispatcherRegistrar::resolve($container));
    }

    #[Test]
    public function aSecondCallAddsTheDispatcherOnlyOnce(): void
    {
        $container = new ContainerBuilder();
        KernelPasses::register($container);
        KernelPasses::register($container);

        $listenerPasses = array_filter(
            $container->getCompilerPassConfig()->getPasses(),
            static fn (object $pass): bool => $pass instanceof RegisterListenersPass,
        );

        self::assertCount(1, $listenerPasses);
    }
}
