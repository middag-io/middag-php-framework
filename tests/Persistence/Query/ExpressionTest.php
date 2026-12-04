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

use Closure;
use InvalidArgumentException;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Query\Expression;
use Middag\Framework\Persistence\Query\QueryBuilder;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A raw expression is written verbatim; a plain string is always checked.
 *
 * @internal
 */
#[CoversClass(Expression::class)]
#[CoversClass(QueryBuilder::class)]
final class ExpressionTest extends TestCase
{
    #[Test]
    public function itKeepsItsTextAsGiven(): void
    {
        $expression = new Expression('COUNT(*) AS total');

        self::assertSame('COUNT(*) AS total', $expression->getValue());
        self::assertSame('COUNT(*) AS total', (string) $expression);
    }

    #[Test]
    public function anEmptyExpressionIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Expression('  ');
    }

    #[Test]
    public function everyAcceptingClauseWritesTheExpressionVerbatimAndKeepsValuesBound(): void
    {
        [$sql, $bindings] = QueryBuilder::for('orders')
            ->select('customer_id', new Expression('SUM(amount) AS spent'))
            ->addSelect(new Expression('COUNT(DISTINCT product_id) AS products'))
            ->where(new Expression('LOWER(status)'), 'paid')
            ->orWhere(new Expression('LOWER(status)'), '=', 'refunded')
            ->groupBy('customer_id', new Expression('LOWER(status)'))
            ->having(new Expression('SUM(amount)'), '>', 100)
            ->orHaving(new Expression('COUNT(*)'), 5)
            ->orderBy(new Expression('SUM(amount)'), 'desc')
            ->orderByDesc(new Expression('COUNT(*)'))
            ->compile();

        self::assertSame(
            'SELECT "customer_id", SUM(amount) AS spent, COUNT(DISTINCT product_id) AS products FROM "orders" '
            . 'WHERE LOWER(status) = ? OR LOWER(status) = ? '
            . 'GROUP BY "customer_id", LOWER(status) HAVING SUM(amount) > ? OR COUNT(*) = ? '
            . 'ORDER BY SUM(amount) desc, COUNT(*) desc',
            $sql,
        );
        self::assertSame(['paid', 'refunded', 100, 5], $bindings);
    }

    #[Test]
    #[DataProvider('aggregatesAsPlainStrings')]
    public function anAggregateWrittenAsAPlainStringIsRejected(Closure $build): void
    {
        $this->expectException(InvalidArgumentException::class);
        $build();
    }

    /**
     * @return iterable<string, array{Closure(): mixed}>
     */
    public static function aggregatesAsPlainStrings(): iterable
    {
        $q = static fn (): QueryBuilder => QueryBuilder::for('orders');

        yield 'select' => [static fn (): QueryBuilder => $q()->select('customer_id', 'COUNT(*) AS total')];

        yield 'select sum' => [static fn (): QueryBuilder => $q()->select('SUM(amount)')];

        yield 'addSelect' => [static fn (): QueryBuilder => $q()->addSelect('COUNT(DISTINCT customer_id) AS c')];

        yield 'having' => [static fn (): QueryBuilder => $q()->having('COUNT(*)', '>', 1)];

        yield 'orHaving' => [static fn (): QueryBuilder => $q()->having('c', 1)->orHaving('MAX(amount)', '>', 1)];

        yield 'orderBy' => [static fn (): QueryBuilder => $q()->orderBy('SUM(amount)')];

        yield 'groupBy' => [static fn (): QueryBuilder => $q()->groupBy('LOWER(status)')];

        yield 'where' => [static fn (): QueryBuilder => $q()->where('LOWER(status)', 'paid')];
    }

    #[Test]
    public function theBuilderAggregateTerminalsStillBuildTheirOwnAggregate(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, customer_id INTEGER, amount INTEGER)');
        $pdo->exec('INSERT INTO orders (customer_id, amount) VALUES (1, 10), (1, 30), (2, 20)');

        $query = QueryBuilder::on(new PdoConnectionAdapter($pdo), 'orders');

        self::assertSame(3, $query->count());
        self::assertSame(2, $query->clone()->distinct()->select('customer_id')->count());
        self::assertSame(60, $query->sum('amount'));
        self::assertEquals(20, $query->avg('amount'));
        self::assertSame(10, $query->min('amount'));
        self::assertSame(30, $query->max('amount'));
        self::assertSame(3, $query->paginate(1, 2)->total());
    }

    #[Test]
    public function anExpressionExecutesAgainstARealDatabase(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, customer_id INTEGER, amount INTEGER)');
        $pdo->exec('INSERT INTO orders (customer_id, amount) VALUES (1, 10), (1, 30), (2, 20)');

        $rows = QueryBuilder::on(new PdoConnectionAdapter($pdo), 'orders')
            ->select('customer_id', new Expression('SUM(amount) AS spent'))
            ->groupBy('customer_id')
            ->having(new Expression('SUM(amount)'), '>', 25)
            ->orderBy(new Expression('SUM(amount)'), 'desc')
            ->get();

        self::assertSame([['customer_id' => 1, 'spent' => 40]], $rows);
    }
}
