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

use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\MysqlSqlDialect;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\PrefixingSqlDialect;
use Middag\Framework\Database\StandardSqlDialect;
use Middag\Framework\Persistence\Query\QueryBuilder;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A union member is written in the dialect of the query that owns the union,
 * even when it was built without a connection.
 *
 * @internal
 */
#[CoversClass(QueryBuilder::class)]
final class QueryBuilderUnionDialectTest extends TestCase
{
    #[Test]
    public function aMemberBuiltWithForUsesTheDialectOfTheMainQuery(): void
    {
        $main = QueryBuilder::on($this->connection(new MysqlSqlDialect()), 'a')
            ->union(QueryBuilder::for('b')->where('y', 2));

        self::assertSame('SELECT * FROM `a` UNION SELECT * FROM `b` WHERE `y` = ?', $main->toSql());
        self::assertSame([2], $main->getBindings());
    }

    #[Test]
    public function aMemberOfAMemberUsesTheDialectOfTheMainQuery(): void
    {
        $inner = QueryBuilder::for('c');
        $main = QueryBuilder::on($this->connection(new MysqlSqlDialect()), 'a')
            ->unionAll(QueryBuilder::for('b')->union($inner));

        self::assertSame('SELECT * FROM `a` UNION ALL SELECT * FROM `b` UNION SELECT * FROM `c`', $main->toSql());
    }

    #[Test]
    public function aMemberWithBoundsInAPrefixedDialectIsPrefixedToo(): void
    {
        $dialect = new PrefixingSqlDialect(new StandardSqlDialect(), 'mdl_');
        $main = QueryBuilder::on($this->connection($dialect), 'a')
            ->union(QueryBuilder::for('b')->limit(1));

        self::assertSame(
            'SELECT * FROM "mdl_a" UNION SELECT * FROM (SELECT * FROM "mdl_b" LIMIT 1) AS "union_part_1"',
            $main->toSql(),
        );
    }

    private function connection(SqlDialectInterface $dialect): PdoConnectionAdapter
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return new PdoConnectionAdapter($pdo, $dialect);
    }
}
