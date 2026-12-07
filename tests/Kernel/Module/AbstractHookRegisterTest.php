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

use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Kernel\Module\AbstractHookRegister;
use Middag\Framework\Tests\Kernel\Module\Fixture\RecordingHookRegister;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The hook-register base a consumer extends: register() drives
 * registerActions() then registerFilters() on the manager it receives, the
 * default implementations register nothing, and a subclass may override
 * register() to change the order.
 *
 * @internal
 */
#[CoversClass(AbstractHookRegister::class)]
final class AbstractHookRegisterTest extends TestCase
{
    protected function setUp(): void
    {
        RecordingHookRegister::reset();
    }

    protected function tearDown(): void
    {
        RecordingHookRegister::reset();
    }

    #[Test]
    public function registerRunsActionsThenFilters(): void
    {
        (new RecordingHookRegister())->register(new HookManager());

        self::assertSame(['actions', 'filters'], RecordingHookRegister::$calls);
    }

    #[Test]
    public function bothStepsRegisterOnTheManagerRegisterReceives(): void
    {
        $hooks = new HookManager();
        $register = new class extends AbstractHookRegister {
            protected function registerActions(HookManagerInterface $hooks): void
            {
                $hooks->addAction('reports.saved', static function (): void {});
            }

            protected function registerFilters(HookManagerInterface $hooks): void
            {
                $hooks->addFilter('reports.title', static fn (string $title): string => strtoupper($title));
            }
        };

        $register->register($hooks);

        self::assertTrue($hooks->hasAction('reports.saved'));
        self::assertSame('Q4', $hooks->applyFilters('reports.title', 'q4'));
    }

    #[Test]
    public function aRegisterThatOverridesOnlyOneStepKeepsTheOtherEmpty(): void
    {
        $hooks = new HookManager();
        $register = new class extends AbstractHookRegister {
            protected function registerFilters(HookManagerInterface $hooks): void
            {
                $hooks->addFilter('reports.title', static fn (string $title): string => $title . '!');
            }
        };

        $register->register($hooks);

        self::assertTrue($hooks->hasFilter('reports.title'));
        self::assertFalse($hooks->hasAction('reports.title'));
        self::assertSame(0, $hooks->didAction('reports.title'));
    }

    #[Test]
    public function theDefaultRegisterTouchesNoHook(): void
    {
        $hooks = $this->createMock(HookManagerInterface::class);
        $hooks->expects(self::never())->method(self::anything());

        (new class extends AbstractHookRegister {})->register($hooks);
    }

    #[Test]
    public function aSubclassMayOverrideRegisterToChangeTheOrder(): void
    {
        $register = new class extends AbstractHookRegister {
            /** @var list<string> */
            public array $calls = [];

            public function register(HookManagerInterface $hooks): void
            {
                $this->registerFilters($hooks);
                $this->registerActions($hooks);
            }

            protected function registerActions(HookManagerInterface $hooks): void
            {
                $this->calls[] = 'actions';
            }

            protected function registerFilters(HookManagerInterface $hooks): void
            {
                $this->calls[] = 'filters';
            }
        };

        $register->register(new HookManager());

        self::assertSame(['filters', 'actions'], $register->calls);
    }
}
