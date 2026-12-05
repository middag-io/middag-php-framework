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

use Middag\Framework\Exception\MiddagLifecycleViolationException;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootFailurePolicyInterface;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\ModuleInterface;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Persistence\Model;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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
        self::assertFalse($container->has(ClockInterface::class));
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
