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

use ArrayObject;
use Closure;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\FacadeLoaderInterface;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Tests\Fixture\Discovery\src\WidgetFacade;
use Middag\Framework\Tests\Fixture\Discovery\src\WidgetInterface;
use Middag\Framework\Tests\Fixture\Discovery\src\WidgetService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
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
    public function order(): void
    {
        $container = new ContainerBuilder();
        $container->register(HookManagerInterface::class, HookManager::class);

        $seen = new ArrayObject();

        // A module pass in the 11-99 window redefines the accessor and tags a
        // host entry; a pass below -8 reads the accessor through findDefinition().
        $container->addCompilerPass(new CallbackPass(static function (ContainerBuilder $builder): void {
            $builder->register(HookManagerInterface::class, HookManager::class)->addTag('module.redefined');
            $builder->register('module.host_entry', stdClass::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        }), PassConfig::TYPE_BEFORE_OPTIMIZATION, 50);
        $container->addCompilerPass(new CallbackPass(static function (ContainerBuilder $builder) use ($seen): void {
            $seen['alias'] = $builder->hasAlias(HookManagerInterface::class);
            $seen['redefined'] = $builder->findDefinition(HookManagerInterface::class)->hasTag('module.redefined');
        }), PassConfig::TYPE_BEFORE_OPTIMIZATION, -12);
        KernelPasses::register($container, [HookFacade::class]);

        $priorities = [];

        foreach ((new ReflectionProperty(PassConfig::class, 'beforeOptimizationPasses'))->getValue($container->getCompilerPassConfig()) as $priority => $passes) {
            foreach ($passes as $pass) {
                $priorities[$pass::class] ??= $priority;
            }
        }

        self::assertSame(FacadeSwapPass::PRIORITY, $priorities[FacadeSwapPass::class]);
        self::assertSame(-8, FacadeSwapPass::PRIORITY);
        self::assertSame(HostVisibilityPass::PRIORITY, $priorities[HostVisibilityPass::class]);
        self::assertSame(-16, HostVisibilityPass::PRIORITY);

        $resettable = MessengerDefinitions::resettableServicePassClass();
        self::assertNotNull($resettable);
        self::assertSame(-32, $priorities[$resettable]);

        $optimizationPasses = array_map(static fn (object $pass): string => $pass::class, $container->getCompilerPassConfig()->getOptimizationPasses());
        self::assertContains(DecoratorServicePass::class, $optimizationPasses, 'decoration runs after the three passes');

        $container->compile();

        self::assertTrue($seen['alias'], 'below -8 the accessor id is an alias');
        self::assertTrue($seen['redefined'], 'findDefinition() follows the alias to the definition the module made');
        self::assertTrue($container->has(HookManagerInterface::class), 'the accessor alias is public');
        self::assertTrue($container->has(FacadeSwapPass::REGISTRY_ID), 'the registry is public');
        self::assertTrue($container->has('module.host_entry'), 'a host entry tagged by a module pass is published');

        AbstractFacade::setFacadeContainer($container);
        $fake = new HookManager();
        HookFacade::swap($fake);
        self::assertSame($fake, $container->get(HookManagerInterface::class), 'the redefined accessor still gets the decorator');
    }

    #[Test]
    public function hostLoader(): void
    {
        $loader = new class implements FacadeLoaderInterface {
            public function load(): void {}

            public function getDefinitions(): array
            {
                return ['Widget' => WidgetFacade::class];
            }
        };
        $container = new ContainerBuilder();
        $container->register(WidgetInterface::class, WidgetService::class);
        KernelPasses::register($container, $loader->getDefinitions());

        $container->compile();

        self::assertTrue($container->has(WidgetInterface::class), 'the accessor of a facade the host loader found is public');
        self::assertInstanceOf(WidgetService::class, $container->get(WidgetInterface::class));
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

/**
 * @internal
 */
final readonly class CallbackPass implements CompilerPassInterface
{
    public function __construct(
        private Closure $callback,
    ) {}

    public function process(ContainerBuilder $container): void
    {
        ($this->callback)($container);
    }
}
