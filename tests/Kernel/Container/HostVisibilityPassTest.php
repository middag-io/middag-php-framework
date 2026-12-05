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

use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\Manager\HookManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Only the visibility pass makes services public for a host: the swap pass
 * tags, and the visibility pass publishes the accessors and the host entries.
 *
 * @internal
 */
#[CoversClass(HostVisibilityPass::class)]
#[CoversClass(FacadeSwapPass::class)]
final class HostVisibilityPassTest extends TestCase
{
    #[Test]
    public function aHostEntryAndAFacadeAccessorArePublished(): void
    {
        $container = new ContainerBuilder();
        $container->register(HookManagerInterface::class, HookManager::class);
        $container->register('host.entry', stdClass::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        $container->register('plain.private', stdClass::class);
        FacadeSwapPass::register($container, [HookFacade::class]);
        $container->compile();

        self::assertTrue($container->has(HookManagerInterface::class));
        self::assertTrue($container->has(FacadeSwapPass::REGISTRY_ID));
        self::assertTrue($container->has('host.entry'));
        self::assertFalse($container->has('plain.private'));
    }

    #[Test]
    public function anIdListedInTheConstructorIsPublishedWhetherAliasOrDefinition(): void
    {
        $container = new ContainerBuilder();
        $container->register('real.service', stdClass::class);
        $container->setAlias('listed.alias', 'real.service');
        $container->register('listed.definition', stdClass::class);
        $container->register('unlisted.definition', stdClass::class);
        $container->addCompilerPass(
            new HostVisibilityPass(['listed.alias', 'listed.definition', 'not.registered']),
            PassConfig::TYPE_BEFORE_OPTIMIZATION,
            HostVisibilityPass::PRIORITY,
        );
        $container->compile();

        self::assertInstanceOf(stdClass::class, $container->get('listed.alias'));
        self::assertInstanceOf(stdClass::class, $container->get('listed.definition'));
        self::assertFalse($container->has('real.service'), 'the alias target stays private');
        self::assertFalse($container->has('unlisted.definition'));
        self::assertFalse($container->has('not.registered'), 'a listed id that is not registered stays absent');
    }

    #[Test]
    public function twoAccessorsOfOneServiceAreBothPublishedAndSwappable(): void
    {
        $container = new ContainerBuilder();
        $container->register(HookManager::class, HookManager::class);
        $container->setAlias(HookManagerInterface::class, HookManager::class);
        FacadeSwapPass::register($container, [HookFacade::class, ConcreteHookFacade::class]);
        $container->compile();

        self::assertTrue($container->has(HookManagerInterface::class));
        self::assertTrue($container->has(HookManager::class));

        AbstractFacade::setFacadeContainer($container);
        $fake = new HookManager();
        ConcreteHookFacade::swap($fake);
        self::assertSame($fake, $container->get(HookManager::class));
        HookFacade::swap($fake);
        self::assertSame($fake, $container->get(HookManagerInterface::class));
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
    }

    #[Test]
    public function theSwapPassAloneMakesNothingPublic(): void
    {
        $container = new ContainerBuilder();
        $container->register(HookManagerInterface::class, HookManager::class);
        $container->addCompilerPass(new FacadeSwapPass([HookFacade::class]), PassConfig::TYPE_BEFORE_OPTIMIZATION, FacadeSwapPass::PRIORITY);
        $container->compile();

        self::assertFalse($container->has(HookManagerInterface::class));
        self::assertFalse($container->has(FacadeSwapPass::REGISTRY_ID));
    }

    #[Test]
    public function aModulePassThatReplacesAnAccessorIsSeenByTheSwap(): void
    {
        $container = new ContainerBuilder();
        $container->register(HookManagerInterface::class, stdClass::class);
        // A module pass (priority 0) replaces the accessor before the swap pass runs.
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->register(HookManagerInterface::class, HookManager::class);
            }
        }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 0);
        FacadeSwapPass::register($container, [HookFacade::class]);
        $container->compile();

        self::assertInstanceOf(HookManager::class, $container->get(HookManagerInterface::class));
    }
}

/**
 * @internal
 */
final class ConcreteHookFacade extends AbstractFacade
{
    public static function getFacadeAccessor(): string
    {
        return HookManager::class;
    }
}
