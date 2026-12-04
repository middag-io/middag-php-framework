<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Manager;

use Middag\Framework\Kernel\Manager\HookManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The hook grammar is WordPress's, not Symfony's: a lower priority runs
 * first, the default priority is 10, callbacks of one priority run in
 * registration order, and every callback runs (there is no propagation to
 * stop). Symfony's dispatcher runs a higher priority first, with a default of
 * 0, and lets a listener stop the event.
 *
 * @internal
 */
#[CoversClass(HookManager::class)]
final class HookManagerGrammarTest extends TestCase
{
    #[Test]
    public function actionsRunLowerPriorityFirstWithTheDefaultAtTen(): void
    {
        $hooks = new HookManager();
        $calls = [];

        $hooks->addAction('app.saved', static function () use (&$calls): void { $calls[] = 'p20'; }, 20);
        $hooks->addAction('app.saved', static function () use (&$calls): void { $calls[] = 'default-a'; });
        $hooks->addAction('app.saved', static function () use (&$calls): void { $calls[] = 'p5'; }, 5);
        $hooks->addAction('app.saved', static function () use (&$calls): void { $calls[] = 'p10'; }, 10);
        $hooks->addAction('app.saved', static function () use (&$calls): void { $calls[] = 'default-b'; });

        $hooks->doAction('app.saved');

        self::assertSame(['p5', 'default-a', 'p10', 'default-b', 'p20'], $calls);
    }

    #[Test]
    public function filtersThreadTheValueInTheSameOrder(): void
    {
        $hooks = new HookManager();

        $hooks->addFilter('app.title', static fn (string $v): string => $v . '-late', 99);
        $hooks->addFilter('app.title', static fn (string $v): string => $v . '-default');
        $hooks->addFilter('app.title', static fn (string $v): string => $v . '-early', 1);

        self::assertSame('t-early-default-late', $hooks->applyFilters('app.title', 't'));
    }

    #[Test]
    public function everyCallbackRunsBecauseNothingStopsPropagation(): void
    {
        $hooks = new HookManager();
        $count = 0;

        for ($i = 0; $i < 5; ++$i) {
            $hooks->addAction('app.ping', static function () use (&$count): void { ++$count; }, $i % 2 === 0 ? 1 : 50);
        }

        $hooks->doAction('app.ping');

        self::assertSame(5, $count);
    }
}
