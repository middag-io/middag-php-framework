<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\ModuleLoaderInterface;
use Middag\Framework\Kernel\Module\ModuleLoader;
use Middag\Framework\Tests\Runtime\Fixture\Modules\AbstractBrokenModule;
use Middag\Framework\Tests\Runtime\Fixture\Modules\AuditModule;
use Middag\Framework\Tests\Runtime\Fixture\Modules\BaseModule;
use Middag\Framework\Tests\Runtime\Fixture\Modules\BaseTwinModule;
use Middag\Framework\Tests\Runtime\Fixture\Modules\CycleAModule;
use Middag\Framework\Tests\Runtime\Fixture\Modules\CycleBModule;
use Middag\Framework\Tests\Runtime\Fixture\Modules\DisabledModule;
use Middag\Framework\Tests\Runtime\Fixture\Modules\GuardedControllerModule;
use Middag\Framework\Tests\Runtime\Fixture\Modules\NeedsDisabledModule;
use Middag\Framework\Tests\Runtime\Fixture\Modules\OrphanModule;
use Middag\Framework\Tests\Runtime\Fixture\Modules\ReportsModule;
use Middag\Framework\Tests\Runtime\Fixture\Modules\UnnamedReportModule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The closed module list of the standalone composition (FW-025, Modules).
 *
 * @internal
 */
#[CoversClass(ModuleLoader::class)]
final class ModuleLoaderTest extends TestCase
{
    #[Test]
    public function itImplementsTheModuleLoaderPort(): void
    {
        self::assertInstanceOf(ModuleLoaderInterface::class, new ModuleLoader([]));
    }

    #[Test]
    public function modulesComeInDependencyOrderAndTiesKeepTheListOrder(): void
    {
        $loader = new ModuleLoader([AuditModule::class, UnnamedReportModule::class, ReportsModule::class, BaseModule::class]);

        $rows = $loader->getDefinitions();

        self::assertSame(['base', 'reports', 'audit', 'unnamed-report-module'], array_column($rows, 'slug'));
        self::assertSame([BaseModule::class, ReportsModule::class, AuditModule::class, UnnamedReportModule::class], array_column($rows, 'class'));
        self::assertSame([0, 1, 2, 3], array_column($rows, 'priority'));
        self::assertSame(['standalone'], array_values(array_unique(array_column($rows, 'group'))));
        self::assertSame([false], array_values(array_unique(array_column($rows, 'hidden'))));
    }

    /**
     * @param list<string> $modules
     */
    #[Test]
    #[DataProvider('invalidLists')]
    public function anInvalidListIsALogicException(array $modules, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);

        // @phpstan-ignore argument.type (the invalid entries are the point)
        (new ModuleLoader($modules))->load();
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: string}>
     */
    public static function invalidLists(): iterable
    {
        yield 'not a class' => [['App\Missing\Module'], 'is not a class'];

        yield 'abstract' => [[AbstractBrokenModule::class], 'must be a concrete class'];

        yield 'not a module' => [[stdClass::class], 'must be a concrete class'];

        yield 'duplicate' => [[BaseModule::class, BaseModule::class], 'listed twice'];

        yield 'same name' => [[BaseModule::class, BaseTwinModule::class], 'share the name "base"'];

        yield 'missing dependency' => [[OrphanModule::class], 'depends on "ghost"'];

        yield 'cycle' => [[CycleAModule::class, CycleBModule::class], 'cycle: cycle-a -> cycle-b -> cycle-a'];
    }

    #[Test]
    public function aDisabledModuleIsSkipped(): void
    {
        $container = new ContainerBuilder();

        $enabled = (new ModuleLoader([BaseModule::class, DisabledModule::class]))->applyTo($container);

        self::assertSame([BaseModule::class], array_map(static fn (object $module): string => $module::class, $enabled));
        self::assertTrue($container->hasParameter('built.base'));
        self::assertFalse($container->hasParameter('built.disabled'), 'no build() for a disabled module');
    }

    #[Test]
    public function aModuleWhoseDependencyIsDisabledIsSkipped(): void
    {
        $container = new ContainerBuilder();
        $loader = new ModuleLoader([NeedsDisabledModule::class, BaseModule::class, DisabledModule::class]);

        $enabled = $loader->applyTo($container);

        self::assertSame([BaseModule::class], array_map(static fn (object $module): string => $module::class, $enabled));
        self::assertSame([BaseModule::class], array_map(static fn (object $module): string => $module::class, $loader->enabled()));
        self::assertFalse($container->hasParameter('built.needs_disabled'), 'no build() for a module whose dependency is off');
    }

    #[Test]
    public function eachModuleThatIsOffHasItsReason(): void
    {
        $loader = new ModuleLoader([NeedsDisabledModule::class, BaseModule::class, DisabledModule::class]);
        self::assertSame([], $loader->off(), 'a start from the dump composes nothing, and repeats nothing');

        $loader->applyTo(new ContainerBuilder());

        self::assertSame(['disabled' => 'set reports.enabled to turn it on', 'needs-disabled' => 'it needs "disabled", which is off'], $loader->off());
    }

    #[Test]
    public function theEnabledClassesAreWrittenToAParameterAndReadBackWithoutABuild(): void
    {
        $container = new ContainerBuilder();
        $loader = new ModuleLoader([BaseModule::class, DisabledModule::class]);

        $enabled = $loader->applyTo($container);

        self::assertSame([BaseModule::class], $container->getParameter(ModuleLoader::ENABLED_PARAMETER));
        self::assertSame($enabled, $loader->modulesOf([BaseModule::class]));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"' . ReportsModule::class . '", which is not listed');
        $loader->modulesOf([ReportsModule::class]);
    }

    #[Test]
    public function modulePassTagsAreSeenByFrameworkPasses(): void
    {
        $container = new ContainerBuilder();
        (new ModuleLoader([GuardedControllerModule::class]))->applyTo($container);
        KernelPasses::register($container);

        // The access configuration pass (priority 0) reads the controller the
        // module pass tagged at 11, and refuses #[Auth] with no authenticator.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(AuthenticatorInterface::class);

        $container->compile();
    }
}
