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

use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\Manager\HookManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

/**
 * The dumped container behaves as the in-memory one.
 *
 * @internal
 */
#[CoversClass(FacadeSwapPass::class)]
final class CachedContainerParityTest extends TestCase
{
    protected function tearDown(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
    }

    #[Test]
    public function aSwapHoldsOnTheDumpedContainer(): void
    {
        $builder = new ContainerBuilder();
        $builder->register(HookManagerInterface::class, HookManager::class);
        FacadeSwapPass::register($builder, [HookFacade::class]);
        $builder->compile();

        $class = 'MiddagSwapParity' . bin2hex(random_bytes(6));
        $code = (new PhpDumper($builder))->dump(['class' => $class]);
        self::assertIsString($code);
        eval('?>' . $code);

        $container = new $class();
        self::assertInstanceOf(Container::class, $container);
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
}
