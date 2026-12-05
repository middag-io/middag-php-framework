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

use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Tests\Kernel\Module\Fixture\RecordingHooks;
use Middag\Framework\Tests\Kernel\Module\Fixture\TestableModule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * @internal
 */
#[CoversClass(AbstractModule::class)]
final class AbstractModuleTest extends TestCase
{
    protected function setUp(): void
    {
        RecordingHooks::$calls = 0;
    }

    #[Test]
    public function bootRunsTheTaggedHooksUnderTheModuleNamespace(): void
    {
        $module = new TestableModule();
        $module->register($this->containerWithHooks([
            RecordingHooks::class => static fn (): RecordingHooks => new RecordingHooks(),
            'Other\Vendor\Hooks' => static fn (): never => self::fail('a hook outside the module namespace never runs'),
        ]));

        $module->boot();

        self::assertSame(1, RecordingHooks::$calls);
    }

    #[Test]
    public function aContainerWithoutTheHookLocatorRunsNothing(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(false);

        $module = new TestableModule();
        $module->register($container);
        $module->registerHooks();

        self::assertSame(0, RecordingHooks::$calls);
    }

    #[Test]
    public function aServiceThatIsNotAHookIsIgnored(): void
    {
        $module = new TestableModule();
        $module->register($this->containerWithHooks([
            RecordingHooks::class => static fn (): stdClass => new stdClass(),
        ]));

        $module->registerHooks();

        self::assertSame(0, RecordingHooks::$calls);
    }

    #[Test]
    public function lifecycleDefaultsComeFromConstants(): void
    {
        $module = new TestableModule();

        self::assertSame('testable', $module->getName());
        self::assertSame('testable', $module->getLabel());
        self::assertSame('1.0.0', $module->getVersion());
        self::assertSame([], $module->getDependencies());
        self::assertTrue($module->isEnabled());
        self::assertTrue($module->isAvailable());
    }

    #[Test]
    public function bundleHooksDefaultToNothingAndThePathIsTheClassDirectory(): void
    {
        $module = new TestableModule();
        $builder = new ContainerBuilder();
        $before = $builder->getCompilerPassConfig()->getPasses();

        $module->build($builder);

        self::assertNull($module->getContainerExtension());
        self::assertEquals($before, $builder->getCompilerPassConfig()->getPasses());
        self::assertSame(__DIR__ . '/Fixture', $module->getPath());
    }

    /**
     * @param array<string, callable(): object> $hooks
     */
    private function containerWithHooks(array $hooks): ContainerInterface
    {
        $locator = new ServiceLocator($hooks);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => KernelPasses::HOOK_REGISTER_LOCATOR === $id);
        $container->method('get')->willReturn($locator);

        return $container;
    }
}
