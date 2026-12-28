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

use LogicException;
use Middag\Framework\Exception\MiddagLifecycleViolationException;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootFailurePolicyInterface;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\ModuleInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Kernel\Fixture\ForeignSlot\ForeignHookFacade;
use Middag\Framework\Tests\Kernel\Fixture\InheritedSlot\InheritingFacade;
use Middag\Framework\Tests\Kernel\Fixture\SlottedComponent\SlottedFacade;
use Middag\Framework\Tests\Kernel\Fixture\SlottedComponent\SlottedHookFacade;
use Middag\Framework\Tests\Kernel\Fixture\StraySlot\StrayFacade;
use Middag\Framework\Tests\Kernel\Fixture\TwoComponents\ComponentAFacade;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;
use stdClass;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface as SymfonyContainerInterface;
use Throwable;

/**
 * The register phase closes once the container is built; registering a
 * synthetic afterwards is a lifecycle violation (it would never reach the container).
 *
 * @internal
 */
#[CoversClass(ContainerFactory::class)]
final class ContainerFactoryLifecycleTest extends TestCase
{
    protected function tearDown(): void
    {
        // build() binds the default Model slot; leave it empty for the next test.
        Model::unsetEventDispatcher();

        foreach ([AbstractFacade::class, SlottedFacade::class] as $slot) {
            $slot::clearResolvedInstances();
            $slot::setFacadeContainer(null);
        }
    }

    #[Test]
    public function buildBindsTheGivenFacadeBase(): void
    {
        $factory = new ContainerFactory();
        $container = $this->buildSlotted($factory);

        self::assertSame($container->get(HookManagerInterface::class), SlottedHookFacade::getFacadeRoot());

        $factory->reset();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Facade container not set. Call ' . SlottedFacade::class);
        SlottedHookFacade::getFacadeRoot();
    }

    #[Test]
    public function buildWithAFacadeBaseLeavesTheDefaultSlotAlone(): void
    {
        $this->buildSlotted(new ContainerFactory());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Facade container not set');
        HookFacade::getFacadeRoot();
    }

    #[Test]
    public function aClassOnTheDefaultSlotIsRefusedWithAFacadeBase(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('[' . HookFacade::class . '] on the default slot');

        (new ContainerFactory())->build($this->hookBootstrap(), facadeBase: SlottedFacade::class);
    }

    #[Test]
    public function aFacadeBaseIsNotForcedToDeclareAHookFacadeByTheDefaultHookManager(): void
    {
        $container = (new ContainerFactory())->build($this->bootstrap(), facadeBase: SlottedFacade::class);

        self::assertInstanceOf(HookManager::class, $container->get(HookManagerInterface::class));
    }

    #[Test]
    public function aPlainBuildResolvesTheDefaultHookManager(): void
    {
        $container = (new ContainerFactory())->build($this->bootstrap());

        self::assertInstanceOf(HookManager::class, $container->get(HookManagerInterface::class));
        self::assertSame($container->get(HookManagerInterface::class), HookFacade::getFacadeRoot());
    }

    #[Test]
    public function anyFacadeOnTheDefaultSlotIsRefusedWithAFacadeBase(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('[' . StrayFacade::class . '] on the default slot');

        (new ContainerFactory())->build(
            $this->hookBootstrap(),
            projectRoot: __DIR__,
            namespace: 'Middag\Framework\Tests\Kernel\Fixture\StraySlot',
            sourceDirectory: 'Fixture/StraySlot',
            facadeBase: SlottedFacade::class,
        );
    }

    #[Test]
    public function aFacadeBaseWithoutItsOwnSlotIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must extend');

        (new ContainerFactory())->build($this->bootstrap(), facadeBase: HookFacade::class);
    }

    #[Test]
    public function aFacadeBaseThatInheritsAnotherSlotIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('[' . InheritingFacade::class . '] must extend');

        (new ContainerFactory())->build($this->bootstrap(), facadeBase: InheritingFacade::class);
    }

    #[Test]
    public function aFacadeOnAnotherComponentsSlotIsRefusedNamingBothSlots(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('[' . ForeignHookFacade::class . '] on the slot [' . ComponentAFacade::class . "], not on the component's slot [" . SlottedFacade::class . ']');

        (new ContainerFactory())->build(
            $this->hookBootstrap(),
            projectRoot: __DIR__,
            namespace: 'Middag\Framework\Tests\Kernel\Fixture\ForeignSlot',
            sourceDirectory: 'Fixture/ForeignSlot',
            facadeBase: SlottedFacade::class,
        );
    }

    #[Test]
    public function aHookFacadeSubclassReplacesTheDefaultOne(): void
    {
        self::assertSame([], FrameworkDefaults::register($this->hookBuilder(), [SlottedHookFacade::class]));
        self::assertSame([HookFacade::class], FrameworkDefaults::register($this->hookBuilder(), [SlottedFacade::class]));

        // Through build(): the discovered subclass is the only hook facade, so
        // the component composition compiles and resolves through its own slot.
        $container = $this->buildSlotted(new ContainerFactory());
        self::assertSame($container->get(HookManagerInterface::class), SlottedHookFacade::getFacadeRoot());
    }

    #[Test]
    public function addSyntheticBeforeBuildIsAllowed(): void
    {
        $factory = new ContainerFactory();
        $factory->addSynthetic('demo.flag', (object) ['ok' => true]);

        $factory->build($this->bootstrap(), ['demo.flag' => null]);

        self::assertTrue($factory->getContainer()?->get('demo.flag')->ok);
    }

    #[Test]
    public function addSyntheticAfterBuildThrowsLifecycleViolation(): void
    {
        $factory = new ContainerFactory();
        $factory->build($this->bootstrap());

        $this->expectException(MiddagLifecycleViolationException::class);
        $factory->addSynthetic('demo.late', (object) []);
    }

    #[Test]
    public function aSecondBuildWithoutResetThrowsLifecycleViolation(): void
    {
        $factory = new ContainerFactory();
        $factory->build($this->bootstrap());

        $this->expectException(MiddagLifecycleViolationException::class);
        $this->expectExceptionMessage('reset()');

        $factory->build($this->bootstrap());
    }

    #[Test]
    public function aRefusedBuildLeavesTheSlotOfAnotherFactoryBound(): void
    {
        $owner = $this->buildSlotted(new ContainerFactory());
        $refused = new ContainerFactory();

        try {
            $refused->build(
                $this->hookBootstrap(),
                projectRoot: __DIR__,
                namespace: 'Middag\Framework\Tests\Kernel\Fixture\StraySlot',
                sourceDirectory: 'Fixture/StraySlot',
                facadeBase: SlottedFacade::class,
            );
            self::fail('the stray facade is refused');
        } catch (LogicException) {
        }

        $refused->reset();

        self::assertSame($owner->get(HookManagerInterface::class), SlottedHookFacade::getFacadeRoot(), 'reset() clears only a slot its build bound');
    }

    #[Test]
    public function resetReopensTheRegisterPhase(): void
    {
        $factory = new ContainerFactory();
        $factory->build($this->bootstrap());
        $factory->reset();

        $factory->addSynthetic('demo.again', (object) []);

        self::assertNull($factory->getContainer());
    }

    #[Test]
    public function resetDiscardsTheContainerAndClearsTheDefaultFacadeSlot(): void
    {
        $factory = new ContainerFactory();
        $container = $factory->build(new class implements BootstrapInterface {
            public function configure(ContainerBuilder $builder): void
            {
                $builder->register(HookManagerInterface::class, HookManager::class);
            }

            public function platform(): string
            {
                return 'test';
            }

            public function getProjectRoot(): string
            {
                return sys_get_temp_dir();
            }

            public function getOptions(): array
            {
                return [];
            }
        });

        $fake = new HookManager();
        HookFacade::swap($fake);
        self::assertSame($fake, $container->get(HookManagerInterface::class));

        $factory->reset();

        self::assertNull($factory->getContainer());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Facade container not set');
        HookFacade::getFacadeRoot();
    }

    #[Test]
    public function buildBindsTheFrameworkDefaultsWithoutAProjectRoot(): void
    {
        $factory = new ContainerFactory();

        $container = $factory->build($this->bootstrap());

        // The defaults are bound and private: the logger factory is a host
        // entry, the clock is reached by injection only.
        self::assertTrue($container->has(LoggerFactory::class));
        self::assertInstanceOf(ContainerBuilder::class, $container);
        self::assertFalse($container->findDefinition(ClockInterface::class)->isPublic());
    }

    #[Test]
    public function buildTracksNoResourcesBecauseTheContainerIsNotDumped(): void
    {
        $container = (new ContainerFactory())->build($this->bootstrap());

        self::assertInstanceOf(ContainerBuilder::class, $container);
        self::assertFalse($container->isTrackingResources());
        self::assertSame([], $container->getResources());
    }

    #[Test]
    public function syntheticDefinitionWithADistinctClassSetsThatClass(): void
    {
        $factory = new ContainerFactory();
        $factory->addSynthetic('demo.svc', new stdClass());

        $container = $factory->build($this->bootstrap(), ['demo.svc' => stdClass::class]);

        self::assertInstanceOf(stdClass::class, $container->get('demo.svc'));
    }

    #[Test]
    public function bootModulesBootsEachAndRoutesFailuresToThePolicy(): void
    {
        $policy = new class implements BootFailurePolicyInterface {
            /** @var list<string> */
            public array $failed = [];

            public function handle(ModuleInterface $module, Throwable $e): void
            {
                $this->failed[] = $module->getName();
            }
        };
        $factory = new ContainerFactory(failurePolicy: $policy);

        $ok = $this->createMock(ModuleInterface::class);
        $ok->method('getName')->willReturn('ok');
        $ok->expects(self::once())->method('boot');

        $bad = $this->createMock(ModuleInterface::class);
        $bad->method('getName')->willReturn('bad');
        $bad->method('boot')->willThrowException(new RuntimeException('boom'));

        $factory->bootModules([$ok, $bad]);

        self::assertSame(['bad'], $policy->failed, 'the failing module is routed to the policy, the healthy one boots');
    }

    #[Test]
    public function registerModulesAnswersTheModulesThatRegisteredAndRoutesFailuresToThePolicy(): void
    {
        $policy = $this->createMock(BootFailurePolicyInterface::class);
        $policy->expects(self::once())->method('handle');
        $container = new Container();

        $ok = $this->createMock(ModuleInterface::class);
        $ok->method('getName')->willReturn('ok');
        $ok->expects(self::once())->method('register')->with($container);

        $bad = $this->createMock(ModuleInterface::class);
        $bad->method('getName')->willReturn('bad');
        $bad->method('register')->willThrowException(new RuntimeException('boom'));

        self::assertSame([$ok], (new ContainerFactory(failurePolicy: $policy))->registerModules([$ok, $bad], $container));

        $this->expectExceptionMessage('boom');
        (new ContainerFactory())->registerModules([$bad], $container);
    }

    private function hookBuilder(): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->register(HookManagerInterface::class, HookManager::class);

        return $builder;
    }

    private function buildSlotted(ContainerFactory $factory): SymfonyContainerInterface
    {
        return $factory->build(
            $this->hookBootstrap(),
            projectRoot: __DIR__,
            namespace: 'Middag\Framework\Tests\Kernel\Fixture\SlottedComponent',
            sourceDirectory: 'Fixture/SlottedComponent',
            facadeBase: SlottedFacade::class,
        );
    }

    private function hookBootstrap(): BootstrapInterface
    {
        return new class implements BootstrapInterface {
            public function configure(ContainerBuilder $builder): void
            {
                $builder->register(HookManagerInterface::class, HookManager::class);
            }

            public function platform(): string
            {
                return 'test';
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
