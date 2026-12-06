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
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Tests\Kernel\Module\Fixture\HookedModule;
use Middag\Framework\Tests\Kernel\Module\Fixture\Nested\NestedHooks;
use Middag\Framework\Tests\Kernel\Module\Fixture\Nested\NestedModule;
use Middag\Framework\Tests\Kernel\Module\Fixture\PingHooks;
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
        NestedHooks::$calls = 0;

        PingHooks::$heard = [];
    }

    #[Test]
    public function aListedRegisterReceivesTheContainersHookManagerAndItsActionFires(): void
    {
        $hooks = new HookManager();
        $module = new HookedModule();
        $module->register($this->containerWithHooks($this->allRegisters(), $hooks));

        $module->boot();

        $hooks->doAction('fixture.ping', 'pong');

        self::assertSame(['pong'], PingHooks::$heard);
        self::assertSame(1, RecordingHooks::$calls);
    }

    #[Test]
    public function nestedNamespacesDoNotCrossRun(): void
    {
        $container = $this->containerWithHooks($this->allRegisters(), new HookManager());
        $parent = new HookedModule();
        $parent->register($container);

        $nested = new NestedModule();
        $nested->register($container);

        $parent->boot();
        self::assertSame(0, NestedHooks::$calls, 'the parent module never runs the register of the module below it');

        $nested->boot();
        self::assertSame(1, NestedHooks::$calls);
        self::assertSame(1, RecordingHooks::$calls, 'the nested module never runs the register of the module above it');
    }

    #[Test]
    public function eachRegisterRunsOncePerBoot(): void
    {
        $module = new HookedModule();
        $module->register($this->containerWithHooks($this->allRegisters(), new HookManager()));

        $module->boot();
        $module->registerHooks();

        self::assertSame(1, RecordingHooks::$calls);
    }

    #[Test]
    public function aModuleWithoutHooksReadsNothing(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects(self::never())->method('get');

        $module = new TestableModule();
        $module->register($container);
        $module->registerHooks();
    }

    #[Test]
    public function aListedClassThatIsNotAHookRegisterServiceFails(): void
    {
        $module = new HookedModule();
        $module->register($this->containerWithHooks([
            RecordingHooks::class => static fn (): stdClass => new stdClass(),
        ], new HookManager()));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(RecordingHooks::class);

        $module->registerHooks();
    }

    #[Test]
    public function aContainerWithoutAHookManagerFails(): void
    {
        $module = new HookedModule();
        $module->register($this->containerWithHooks($this->allRegisters(), null));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(HookManagerInterface::class);

        $module->registerHooks();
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
     * @return array<string, callable(): object>
     */
    private function allRegisters(): array
    {
        return [
            RecordingHooks::class => static fn (): RecordingHooks => new RecordingHooks(),
            PingHooks::class => static fn (): PingHooks => new PingHooks(),
            NestedHooks::class => static fn (): NestedHooks => new NestedHooks(),
        ];
    }

    /**
     * @param array<string, callable(): object> $registers
     */
    private function containerWithHooks(array $registers, ?HookManagerInterface $hooks): ContainerInterface
    {
        $services = [KernelPasses::HOOK_REGISTER_LOCATOR => new ServiceLocator($registers)];

        if ($hooks instanceof HookManagerInterface) {
            $services[HookManagerInterface::class] = $hooks;
        }

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => isset($services[$id]));
        $container->method('get')->willReturnCallback(static fn (string $id): object => $services[$id]);

        return $container;
    }
}
