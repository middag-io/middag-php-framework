<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Query;

use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Query\QueryBuilder;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-013: the builder is mutable like Illuminate\Database\Query\Builder, clone()
 * branches it, and the terminals leave the caller's builder unchanged.
 *
 * @internal
 */
#[CoversClass(QueryBuilder::class)]
final class QueryBuilderMutabilityTest extends TestCase
{
    #[Test]
    public function fluentCallsAccumulateOnTheReceiver(): void
    {
        $q = QueryBuilder::for('orders');
        $q->where('a', 1);
        $q->where('b', 2);

        self::assertSame('SELECT * FROM "orders" WHERE "a" = ? AND "b" = ?', $q->toSql());
        self::assertSame([1, 2], $q->getBindings());
        self::assertSame($q, $q->orderBy('a'));
    }

    #[Test]
    public function cloneIsolatesBranchesOfASharedBase(): void
    {
        $base = QueryBuilder::for('orders')->where('tenant', '=', 7);
        $open = $base->clone()->where('status', '=', 'open');
        $paid = $base->clone()->where('status', '=', 'paid');

        self::assertNotSame($base, $open);
        self::assertSame('SELECT * FROM "orders" WHERE "tenant" = ?', $base->toSql());
        self::assertSame([7, 'open'], $open->getBindings());
        self::assertSame([7, 'paid'], $paid->getBindings());
    }

    #[Test]
    public function nestedGroupsAndUnionArgumentsAreIndependentAfterClone(): void
    {
        $base = QueryBuilder::for('orders')->where(static function (QueryBuilder $q): void {
            $q->where('a', 1);
        });
        $copy = $base->clone();

        // Same compiled form, but no shared nested builder behind them.
        self::assertSame($base->toSql(), $copy->toSql());
        $before = $base->toSql();
        $copy->where(static function (QueryBuilder $q): void {
            $q->where('z', 9);
        });
        self::assertSame($before, $base->toSql());

        $other = QueryBuilder::for('archive')->where('a', 1);
        $unioned = QueryBuilder::for('orders')->union($other);
        $other->where('late', 1);

        self::assertStringNotContainsString('late', $unioned->toSql());
        self::assertStringNotContainsString('late', $unioned->clone()->toSql());
    }

    #[Test]
    public function terminalsLeaveTheBuilderUntouched(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, tenant INTEGER, amount INTEGER)');
        for ($i = 1; $i <= 7; ++$i) {
            $pdo->exec(sprintf('INSERT INTO orders (tenant, amount) VALUES (7, %d)', $i * 10));
        }

        $q = QueryBuilder::on(new PdoConnectionAdapter($pdo), 'orders')->where('tenant', 7)->orderBy('id');
        $sql = $q->toSql();
        $bindings = $q->getBindings();
        $assertUntouched = function () use ($q, $sql, $bindings): void {
            self::assertSame($sql, $q->toSql());
            self::assertSame($bindings, $q->getBindings());
        };

        self::assertSame(7, $q->count());
        $assertUntouched();
        self::assertTrue($q->exists());
        $assertUntouched();
        self::assertSame(3, count($q->paginate(2, 3)->items()));
        $assertUntouched();
        self::assertNotNull($q->first());
        $assertUntouched();
        self::assertNotNull($q->find(1));
        $assertUntouched();
        self::assertSame(10, (int) $q->value('amount'));
        $assertUntouched();
        self::assertCount(7, $q->pluck('amount'));
        $assertUntouched();

        $pages = 0;
        $q->chunk(3, static function (array $rows) use (&$pages): void {
            ++$pages;
        });
        self::assertSame(3, $pages);
        $assertUntouched();

        self::assertCount(7, iterator_to_array($q->lazy(2), false));
        $assertUntouched();
        self::assertCount(7, iterator_to_array($q->cursor(), false));
        $assertUntouched();

        self::assertSame(280, (int) $q->sum('amount'));
        self::assertEquals(40, $q->avg('amount'));
        self::assertSame(10, (int) $q->min('amount'));
        self::assertSame(70, (int) $q->max('amount'));
        $assertUntouched();
    }
}
