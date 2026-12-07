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

use InvalidArgumentException;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\Manager\HookManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * One slot per facade base: two kernels bound to two slots do not collide, and
 * a component moves HookFacade into its own slot.
 *
 * @internal
 */
#[CoversClass(AbstractFacade::class)]
#[CoversClass(HookFacade::class)]
final class FacadeSlotTest extends TestCase
{
    protected function setUp(): void
    {
        $this->resetSlots();
    }

    protected function tearDown(): void
    {
        $this->resetSlots();
    }

    #[Test]
    public function twoSlotsResolveFromTheirOwnContainers(): void
    {
        [$default, $defaultHooks] = $this->kernel();
        [$component, $componentHooks] = $this->kernel();
        AbstractFacade::setFacadeContainer($default);
        ComponentFacade::setFacadeContainer($component);

        self::assertSame($defaultHooks, HookFacade::getFacadeRoot());
        self::assertSame($componentHooks, ComponentHookFacade::getFacadeRoot());
    }

    #[Test]
    public function aSwapInOneSlotDoesNotReachTheOther(): void
    {
        [$default, $defaultHooks] = $this->kernel();
        [$component] = $this->kernel();
        AbstractFacade::setFacadeContainer($default);
        ComponentFacade::setFacadeContainer($component);

        $fake = new HookManager();
        ComponentHookFacade::swap($fake);

        self::assertSame($fake, ComponentHookFacade::getFacadeRoot());
        self::assertSame($fake, $component->get(HookManagerInterface::class));
        self::assertSame($defaultHooks, HookFacade::getFacadeRoot());
        self::assertSame($defaultHooks, $default->get(HookManagerInterface::class));
    }

    #[Test]
    public function clearResolvedInstancesClearsOnlyItsSlot(): void
    {
        [$default] = $this->kernel();
        [$component] = $this->kernel();
        AbstractFacade::setFacadeContainer($default);
        ComponentFacade::setFacadeContainer($component);

        $defaultFake = new HookManager();
        $componentFake = new HookManager();
        HookFacade::swap($defaultFake);
        ComponentHookFacade::swap($componentFake);

        ComponentFacade::clearResolvedInstances();

        self::assertNotSame($componentFake, ComponentHookFacade::getFacadeRoot());
        self::assertSame($defaultFake, HookFacade::getFacadeRoot());
        self::assertSame($defaultFake, $default->get(HookManagerInterface::class));
    }

    #[Test]
    public function anOccupiedSlotGetsTheNewContainerAndAWarning(): void
    {
        [$first] = $this->kernel();
        [$second, $secondHooks] = $this->kernel(new TestLogger());
        $logger = $second->get(LoggerInterface::class);
        self::assertInstanceOf(TestLogger::class, $logger);

        AbstractFacade::setFacadeContainer($first);
        AbstractFacade::setFacadeContainer($second);

        self::assertSame($secondHooks, HookFacade::getFacadeRoot());
        self::assertSame([['warning', ['slot' => AbstractFacade::class, 'container' => $second::class, 'previous' => $first::class]]], $logger->records);
    }

    #[Test]
    public function theWarningReachesBothContainers(): void
    {
        [$first] = $this->kernel(new TestLogger());
        [$second] = $this->kernel(new TestLogger());
        $previousLogger = $first->get(LoggerInterface::class);
        $newLogger = $second->get(LoggerInterface::class);
        self::assertInstanceOf(TestLogger::class, $previousLogger);
        self::assertInstanceOf(TestLogger::class, $newLogger);

        ComponentFacade::setFacadeContainer($first);
        ComponentFacade::setFacadeContainer($second);

        $expected = [['warning', ['slot' => ComponentFacade::class, 'container' => $second::class, 'previous' => $first::class]]];
        self::assertSame($expected, $newLogger->records);
        self::assertSame($expected, $previousLogger->records);
    }

    #[Test]
    public function slotOfReadsTheDeclaredSlot(): void
    {
        self::assertSame(AbstractFacade::class, AbstractFacade::slotOf(HookFacade::class));
        self::assertSame(ComponentFacade::class, AbstractFacade::slotOf(ComponentFacade::class));
        self::assertSame(ComponentFacade::class, AbstractFacade::slotOf(ComponentHookFacade::class));

        $this->expectException(InvalidArgumentException::class);
        AbstractFacade::slotOf(self::class);
    }

    #[Test]
    public function aReplacedContainerLeavesNoInstanceOrSwapOfThePreviousOne(): void
    {
        [$first, $firstHooks] = $this->kernel();
        [$second, $secondHooks] = $this->kernel();
        AbstractFacade::setFacadeContainer($first);
        self::assertSame($firstHooks, HookFacade::getFacadeRoot());
        $fake = new HookManager();
        HookFacade::swap($fake);

        AbstractFacade::setFacadeContainer($second);

        self::assertSame($secondHooks, HookFacade::getFacadeRoot());
        self::assertSame($firstHooks, $first->get(HookManagerInterface::class));
    }

    #[Test]
    public function theSameContainerKeepsTheCacheAndTheSwap(): void
    {
        [$container] = $this->kernel();
        AbstractFacade::setFacadeContainer($container);
        $fake = new HookManager();
        HookFacade::swap($fake);

        AbstractFacade::setFacadeContainer($container);

        self::assertSame($fake, HookFacade::getFacadeRoot());
        self::assertSame($fake, $container->get(HookManagerInterface::class));
    }

    #[Test]
    public function withoutALoggerTheWarningGoesToThePhpErrorLog(): void
    {
        [$first] = $this->kernel();
        [$second, $secondHooks] = $this->kernel();
        $file = tempnam(sys_get_temp_dir(), 'slot');
        self::assertIsString($file);
        $previous = ini_set('error_log', $file);

        try {
            AbstractFacade::setFacadeContainer($first);
            AbstractFacade::setFacadeContainer($second);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }

        self::assertSame($secondHooks, HookFacade::getFacadeRoot());
        self::assertStringContainsString('The facade slot ' . AbstractFacade::class . ' already held another container', (string) file_get_contents($file));
        unlink($file);
    }

    #[Test]
    public function aFailingLoggerNeverStopsTheSwitch(): void
    {
        [$first] = $this->kernel();
        [$second, $secondHooks] = $this->kernel(new ThrowingLogger());

        AbstractFacade::setFacadeContainer($first);
        AbstractFacade::setFacadeContainer($second);

        self::assertSame($secondHooks, HookFacade::getFacadeRoot());
    }

    #[Test]
    public function theSameContainerOrNullLogsNothing(): void
    {
        [$container] = $this->kernel(new TestLogger());
        $logger = $container->get(LoggerInterface::class);
        self::assertInstanceOf(TestLogger::class, $logger);

        AbstractFacade::setFacadeContainer($container);
        AbstractFacade::setFacadeContainer($container);
        AbstractFacade::setFacadeContainer(null);
        AbstractFacade::setFacadeContainer($container);

        self::assertSame([], $logger->records);
    }

    /**
     * @return array{ContainerBuilder, object}
     */
    private function kernel(?LoggerInterface $logger = null): array
    {
        $container = new ContainerBuilder();

        if ($logger instanceof LoggerInterface) {
            $container->register(LoggerInterface::class)->setSynthetic(true)->setPublic(true);
        }

        $container->register(HookManagerInterface::class, HookManager::class);
        FacadeSwapPass::register($container, [HookFacade::class]);
        $container->compile();

        if ($logger instanceof LoggerInterface) {
            $container->set(LoggerInterface::class, $logger);
        }

        return [$container, $container->get(HookManagerInterface::class)];
    }

    private function resetSlots(): void
    {
        foreach ([AbstractFacade::class, ComponentFacade::class] as $slot) {
            $slot::clearResolvedInstances();
            $slot::setFacadeContainer(null);
        }
    }
}

/**
 * @internal
 */
abstract class ComponentFacade extends AbstractFacade
{
    protected static function facadeSlot(): string
    {
        return ComponentFacade::class;
    }
}

/**
 * @internal
 */
final class ComponentHookFacade extends HookFacade
{
    protected static function facadeSlot(): string
    {
        return ComponentFacade::class;
    }
}

/**
 * @internal
 */
final class TestLogger extends AbstractLogger
{
    /** @var list<array{mixed, array<mixed>}> */
    public array $records = [];

    /**
     * @param array<mixed> $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, $context];
    }
}

/**
 * @internal
 */
final class ThrowingLogger extends AbstractLogger
{
    /**
     * @param array<mixed> $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        throw new RuntimeException('logger down');
    }
}
