<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Contract;

use LogicException;
use Middag\Framework\Kernel\Contract\FacadeInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Tests\Kernel\Facade\Fixture\FakeGreeter;
use Middag\Framework\Tests\Kernel\Facade\Fixture\GreeterFacade;
use Middag\Framework\Tests\Kernel\Facade\Fixture\GreeterInterface;
use Middag\Framework\Tests\Kernel\Facade\Fixture\RealGreeter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * `FacadeInterface::getFacadeAccessor()` names the service a facade resolves:
 * the facade root is the container's service under that id, and the swap
 * pass makes that id swappable.
 *
 * @internal
 */
#[CoversClass(AbstractFacade::class)]
final class FacadeInterfaceTest extends TestCase
{
    protected function tearDown(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
    }

    #[Test]
    public function everyFacadeImplementsTheContract(): void
    {
        self::assertTrue(is_subclass_of(AbstractFacade::class, FacadeInterface::class));
        self::assertSame(GreeterInterface::class, GreeterFacade::getFacadeAccessor());
    }

    #[Test]
    public function theFacadeRootIsTheServiceTheAccessorNames(): void
    {
        $container = new ContainerBuilder();
        $container->register(GreeterInterface::class, RealGreeter::class)->setPublic(true);
        FacadeSwapPass::register($container, [GreeterFacade::class]);
        $container->compile();

        AbstractFacade::setFacadeContainer($container);

        self::assertInstanceOf(RealGreeter::class, GreeterFacade::getFacadeRoot());

        // The id the accessor names is the one a swap replaces for every reader.
        GreeterFacade::swap(new FakeGreeter());
        self::assertInstanceOf(FakeGreeter::class, $container->get(GreeterInterface::class));
    }

    #[Test]
    public function anAccessorThatNamesNoServiceIsRefusedAtTheCompile(): void
    {
        $container = new ContainerBuilder();
        FacadeSwapPass::register($container, [GreeterFacade::class]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The facade accessor "' . GreeterInterface::class . '" names no service');

        $container->compile();
    }
}
