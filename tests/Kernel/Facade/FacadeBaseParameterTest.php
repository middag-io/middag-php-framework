<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Facade;

use LogicException;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Kernel\Fixture\ForeignSlot\ForeignHookFacade;
use Middag\Framework\Tests\Kernel\Fixture\InheritedSlot\InheritingFacade;
use Middag\Framework\Tests\Kernel\Fixture\SlottedComponent\SlottedFacade;
use Middag\Framework\Tests\Kernel\Fixture\SlottedComponent\SlottedHookFacade;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * FW-022: the parameter `middag.facade_base` names the component's facade base,
 * and `FacadeSwapPass` refuses at the compile a facade on another slot. A host
 * that builds its own container gets the check by setting the parameter;
 * without it nothing is checked.
 *
 * @internal
 */
#[CoversClass(FacadeSwapPass::class)]
#[CoversClass(ContainerFactory::class)]
final class FacadeBaseParameterTest extends TestCase
{
    protected function tearDown(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        SlottedFacade::clearResolvedInstances();
        SlottedFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function aHandBuiltBuilderWithTheParameterRefusesAFacadeOnAnotherSlot(): void
    {
        $container = $this->builder([ForeignHookFacade::class]);
        $container->setParameter(FacadeSwapPass::FACADE_BASE_PARAMETER, SlottedFacade::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('[' . ForeignHookFacade::class . '] on the slot [');

        $container->compile();
    }

    #[Test]
    public function aHandBuiltBuilderWithTheParameterRefusesAFacadeOnTheDefaultSlot(): void
    {
        $container = $this->builder([HookFacade::class]);
        $container->setParameter(FacadeSwapPass::FACADE_BASE_PARAMETER, SlottedFacade::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('[' . HookFacade::class . '] on the default slot');

        $container->compile();
    }

    #[Test]
    public function aHandBuiltBuilderWithTheParameterAcceptsAFacadeOnTheComponentSlot(): void
    {
        $container = $this->builder([SlottedHookFacade::class]);
        $container->setParameter(FacadeSwapPass::FACADE_BASE_PARAMETER, SlottedFacade::class);

        $container->compile();

        self::assertInstanceOf(HookManager::class, $container->get(HookManagerInterface::class));
    }

    #[Test]
    public function withoutTheParameterNoSlotIsChecked(): void
    {
        $container = $this->builder([ForeignHookFacade::class]);

        $container->compile();

        self::assertFalse($container->hasParameter(FacadeSwapPass::FACADE_BASE_PARAMETER));
        self::assertInstanceOf(HookManager::class, $container->get(HookManagerInterface::class));
    }

    #[Test]
    #[DataProvider('invalidBases')]
    public function aParameterThatNamesNoFacadeBaseIsRefusedAtTheBuild(mixed $value, string $shown): void
    {
        $container = $this->builder([SlottedHookFacade::class]);
        $container->setParameter(FacadeSwapPass::FACADE_BASE_PARAMETER, $value);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The parameter "middag.facade_base" must name an existing class that extends ' . AbstractFacade::class . ' and declares its own facadeSlot(), which returns the class itself; it is ' . $shown . '.');

        $container->compile();
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidBases(): iterable
    {
        yield 'a missing class' => ['Acme\Missing\Facade', '[Acme\Missing\Facade]'];

        yield 'a class that is no facade' => [HookManager::class, '[' . HookManager::class . ']'];

        yield 'a facade whose slot is another class' => [InheritingFacade::class, '[' . InheritingFacade::class . ']'];

        yield 'not a string' => [42, 'int'];
    }

    #[Test]
    public function theFactorySetsTheParameterFromItsFacadeBase(): void
    {
        $container = (new ContainerFactory())->build($this->bootstrap(), facadeBase: SlottedFacade::class);

        self::assertSame(SlottedFacade::class, $container->getParameter(FacadeSwapPass::FACADE_BASE_PARAMETER));
    }

    #[Test]
    public function theFactoryLeavesTheParameterUnsetForTheDefaultSlot(): void
    {
        $container = (new ContainerFactory())->build($this->bootstrap());

        self::assertFalse($container->hasParameter(FacadeSwapPass::FACADE_BASE_PARAMETER));
    }

    /**
     * @param list<class-string<AbstractFacade>> $facades
     */
    private function builder(array $facades): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(HookManagerInterface::class, HookManager::class)->setPublic(true);
        FacadeSwapPass::register($container, $facades);

        return $container;
    }

    private function bootstrap(): BootstrapInterface
    {
        return new class implements BootstrapInterface {
            public function configure(ContainerBuilder $builder): void {}

            public function platform(): string
            {
                return 'standalone';
            }

            public function getProjectRoot(): string
            {
                return '';
            }

            /** @return array<string, mixed> */
            public function getOptions(): array
            {
                return [];
            }
        };
    }
}
