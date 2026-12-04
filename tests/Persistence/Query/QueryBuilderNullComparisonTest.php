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
 * FW-013: where(col, null) is IS NULL, never `col = NULL`
 * (Illuminate\Database\Query\Builder::where()).
 *
 * @internal
 */
#[CoversClass(QueryBuilder::class)]
final class QueryBuilderNullComparisonTest extends TestCase
{
    #[Test]
    public function aNullValueWithTheEqualityShortcutIsIsNull(): void
    {
        $q = QueryBuilder::for('t')->where('a', null);

        self::assertSame('SELECT * FROM "t" WHERE "a" IS NULL', $q->toSql());
        self::assertSame([], $q->getBindings());
    }

    #[Test]
    public function aNullValueWithAnExplicitEqualsIsIsNull(): void
    {
        self::assertSame('SELECT * FROM "t" WHERE "a" IS NULL', QueryBuilder::for('t')->where('a', '=', null)->toSql());
    }

    #[Test]
    public function aNullValueWithNotEqualIsIsNotNull(): void
    {
        self::assertSame('SELECT * FROM "t" WHERE "a" IS NOT NULL', QueryBuilder::for('t')->where('a', '<>', null)->toSql());
        self::assertSame('SELECT * FROM "t" WHERE "a" IS NOT NULL', QueryBuilder::for('t')->where('a', '!=', null)->toSql());
    }

    #[Test]
    public function orWhereHonoursTheSameRule(): void
    {
        $q = QueryBuilder::for('t')->where('a', 1)->orWhere('b', null)->orWhere('c', '<>', null);

        self::assertSame('SELECT * FROM "t" WHERE "a" = ? OR "b" IS NULL OR "c" IS NOT NULL', $q->toSql());
        self::assertSame([1], $q->getBindings());
    }
}
