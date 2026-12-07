<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Module;

use LogicException;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use Middag\Framework\Kernel\Module\ModuleLoader;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Alpha\AlphaHooks;
use Middag\Framework\Tests\Http\Fixture\PlainActionController;
use Middag\Framework\Tests\Kernel\Module\Fixture\Composition\ExtensionModule;
use Middag\Framework\Tests\Kernel\Module\Fixture\Composition\HookOwnerModule;
use Middag\Framework\Tests\Kernel\Module\Fixture\Composition\HookSharingModule;
use Middag\Framework\Tests\Kernel\Module\Fixture\Composition\RecordingExtension;
use Middag\Framework\Tests\Kernel\Module\Fixture\Composition\WindowModule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A module composes on the component's builder (FW-022, Component composition):
 * its extension loads with no configuration and its compiler pass runs, before
 * the compile and in the same builder; a pass that tags services for a
 * framework consumer pass uses the window 11 to 99.
 *
 * @internal
 */
#[CoversClass(ModuleLoader::class)]
final class ModuleCompositionTest extends TestCase
{
    protected function tearDown(): void
    {
        WindowModule::$priority = 11;
    }

    #[Test]
    public function theModuleExtensionLoadsWithoutConfigAndItsPassRuns(): void
    {
        $container = new ContainerBuilder();

        (new ModuleLoader([ExtensionModule::class]))->applyTo($container);
        $container->compile();

        self::assertSame([[]], $container->getParameter('module_fixture.configs'), 'loaded once, with an empty configuration');
        self::assertTrue($container->getParameter('module_fixture.pass_ran'));
        self::assertTrue($container->has('module_fixture.service'), 'the extension wrote into the same builder');
    }

    #[Test]
    public function aConfigurationAlreadyGivenIsNotReplaced(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new RecordingExtension());
        $container->loadFromExtension('module_fixture', ['given' => true]);

        (new ModuleLoader([ExtensionModule::class]))->applyTo($container);
        $container->compile();

        self::assertSame([['given' => true]], $container->getParameter('module_fixture.configs'));
    }

    #[Test]
    public function modulePassPriorityWindow(): void
    {
        // Inside the window the consumers see the tags whatever the order of
        // registration: before the framework passes, as in the composition,
        // or after them.
        foreach ([true, false] as $modulesFirst) {
            self::assertSame([true, true], $this->seenAt(11, $modulesFirst), 'priority 11');
            self::assertSame([true, true], $this->seenAt(99, $modulesFirst), 'priority 99');
        }
    }

    #[Test]
    public function aModulePassOutsideTheWindowIsRefused(): void
    {
        // At 10 or below a pass shares or follows the consumers' priority, and
        // at 100 or above it runs among the passes Symfony runs first.
        foreach ([10, 100, 0, -200] as $priority) {
            try {
                $this->seenAt($priority, false);
                self::fail(sprintf('priority %d is refused', $priority));
            } catch (LogicException $logicException) {
                self::assertStringContainsString(WindowModule::class, $logicException->getMessage());
                self::assertStringContainsString(sprintf('priority %d', $priority), $logicException->getMessage());
            }
        }
    }

    #[Test]
    public function aHookRegisterListedByTwoEnabledModulesIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(sprintf('The hook register %s is listed by the modules %s and %s', AlphaHooks::class, HookOwnerModule::class, HookSharingModule::class));

        (new ModuleLoader([HookOwnerModule::class, HookSharingModule::class]))->applyTo(new ContainerBuilder());
    }

    /**
     * @return array{0: bool, 1: bool} whether the controller locator pass and the recurring command pass saw the tags
     */
    private function seenAt(int $priority, bool $modulesFirst): array
    {
        WindowModule::$priority = $priority;
        $container = new ContainerBuilder();
        $loader = new ModuleLoader([WindowModule::class]);

        if ($modulesFirst) {
            $loader->applyTo($container);
        }

        $container->addCompilerPass(new ControllerLocatorPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        RecurringCommandPass::register($container);

        if (!$modulesFirst) {
            $loader->applyTo($container);
        }

        // Keep the private catalog to read it after the compile.
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->compile();

        $controllers = $container->getParameter(ControllerLocatorPass::CLASSES_PARAMETER);
        $catalog = $container->getDefinition(RecurringCommandCatalog::class)->getArgument(0);

        return [
            \is_array($controllers) && \in_array(PlainActionController::class, $controllers, true),
            \is_array($catalog) && [] !== $catalog,
        ];
    }
}
