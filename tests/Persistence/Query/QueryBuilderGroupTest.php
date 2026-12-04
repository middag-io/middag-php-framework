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

use Middag\Framework\Persistence\Query\QueryBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-013: a group closure receives a new builder, its return value is ignored
 * and an empty group adds nothing (Illuminate whereNested / forNestedWhere).
 *
 * @internal
 */
#[CoversClass(QueryBuilder::class)]
final class QueryBuilderGroupTest extends TestCase
{
    #[Test]
    public function theClosureReceivesANewBuilderOnTheSameTable(): void
    {
        $outer = QueryBuilder::for('orders');
        $received = null;
        $outer->where(static function (QueryBuilder $q) use (&$received): void {
            $received = $q;
        });

        self::assertInstanceOf(QueryBuilder::class, $received);
        self::assertNotSame($outer, $received);
        self::assertSame('orders', $received->getTable());
    }

    #[Test]
    public function theReturnValueIsIgnored(): void
    {
        $void = QueryBuilder::for('t')->where(static function (QueryBuilder $q): void {
            $q->where('a', 1)->orWhere('b', 2);
        });
        $returning = QueryBuilder::for('t')->where(static fn (QueryBuilder $q): QueryBuilder => $q->where('a', 1)->orWhere('b', 2));
        $other = QueryBuilder::for('t')->where(static function (QueryBuilder $q): string {
            $q->where('a', 1)->orWhere('b', 2);

            return 'ignored';
        });

        self::assertSame('SELECT * FROM "t" WHERE ("a" = ? OR "b" = ?)', $void->toSql());
        self::assertSame($void->toSql(), $returning->toSql());
        self::assertSame($void->toSql(), $other->toSql());
        self::assertSame([1, 2], $void->getBindings());
    }

    #[Test]
    public function anEmptyGroupAddsNothing(): void
    {
        $q = QueryBuilder::for('t')->where('a', 1);
        $q->where(static function (QueryBuilder $g): void {});
        $q->orWhere(static fn (QueryBuilder $g): null => null);

        self::assertSame('SELECT * FROM "t" WHERE "a" = ?', $q->toSql());
        self::assertSame([1], $q->getBindings());
        self::assertSame('SELECT * FROM "t"', QueryBuilder::for('t')->where(static function (): void {})->toSql());
    }

    #[Test]
    public function groupsNestAndKeepTheirBoolean(): void
    {
        $q = QueryBuilder::for('t')->where('x', 0)->orWhere(static function (QueryBuilder $g): void {
            $g->where('a', 1)->where(static function (QueryBuilder $h): void {
                $h->where('b', 2)->orWhere('c', 3);
            });
        });

        self::assertSame('SELECT * FROM "t" WHERE "x" = ? OR ("a" = ? AND ("b" = ? OR "c" = ?))', $q->toSql());
    }
}
