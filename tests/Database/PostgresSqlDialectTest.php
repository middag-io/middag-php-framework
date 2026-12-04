<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database;

use InvalidArgumentException;
use Middag\Framework\Database\PostgresSqlDialect;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(PostgresSqlDialect::class)]
final class PostgresSqlDialectTest extends TestCase
{
    #[Test]
    public function limitOffsetEmitsBothBounds(): void
    {
        self::assertSame(' LIMIT 10 OFFSET 20', (new PostgresSqlDialect())->limitOffset(10, 20));
    }

    #[Test]
    public function limitOffsetEmitsLimitOnly(): void
    {
        self::assertSame(' LIMIT 10', (new PostgresSqlDialect())->limitOffset(10, null));
    }

    #[Test]
    public function limitOffsetEmitsABareOffsetWithoutALimit(): void
    {
        $sql = (new PostgresSqlDialect())->limitOffset(null, 5);

        self::assertSame(' OFFSET 5', $sql);
        self::assertStringNotContainsString('-1', $sql, 'the SQLite sentinel is invalid in PostgreSQL');
        self::assertStringNotContainsString('18446744073709551615', $sql, 'the MySQL sentinel is invalid in PostgreSQL');
    }

    #[Test]
    public function limitOffsetTreatsZeroOffsetAsNoOffset(): void
    {
        self::assertSame(' LIMIT 10', (new PostgresSqlDialect())->limitOffset(10, 0));
        self::assertSame('', (new PostgresSqlDialect())->limitOffset(null, 0));
    }

    #[Test]
    public function limitOffsetIsEmptyWithoutBounds(): void
    {
        self::assertSame('', (new PostgresSqlDialect())->limitOffset(null, null));
    }

    #[Test]
    public function tableAndCompareTextPassThrough(): void
    {
        $dialect = new PostgresSqlDialect();

        self::assertSame('app_items', $dialect->table('app_items'));
        self::assertSame('public.app_items', $dialect->table('public.app_items'));
        self::assertSame('body', $dialect->compareText('body'));
    }

    #[Test]
    public function identifiersAreQuotedByQuoteIdentifierOnly(): void
    {
        $dialect = new PostgresSqlDialect();

        // table() and compareText() stay verbatim: the query layer quotes the
        // dotted segments of a table name itself, and a column is compared as is.
        self::assertSame('public.AppItems', $dialect->table('public.AppItems'));
        self::assertSame('Body', $dialect->compareText('Body'));
        self::assertSame('"user"', $dialect->quoteIdentifier('user'));
        self::assertSame('"createdAt"', $dialect->quoteIdentifier('createdAt'));
        self::assertSame('"a""b"', $dialect->quoteIdentifier('a"b'));
        self::assertSame(' ON CONFLICT ("Id") DO UPDATE SET "Name" = EXCLUDED."Name"', $dialect->upsertClause(['Id'], ['Name']));
    }

    #[Test]
    public function inClauseEmitsNamedPlaceholders(): void
    {
        [$sql, $params] = (new PostgresSqlDialect())->inClause([1, 2], 'x');

        self::assertSame('IN (:x0, :x1)', $sql);
        self::assertSame(['x0' => 1, 'x1' => 2], $params);
    }

    #[Test]
    public function inClauseMatchesNothingWhenEmpty(): void
    {
        [$sql, $params] = (new PostgresSqlDialect())->inClause([]);

        self::assertSame('IN (NULL) AND 1 = 0', $sql);
        self::assertSame([], $params);
    }

    #[Test]
    public function lockClauseEmitsForUpdateAndForShare(): void
    {
        $dialect = new PostgresSqlDialect();

        self::assertSame(' FOR UPDATE', $dialect->lockClause('update'));
        self::assertSame(' FOR SHARE', $dialect->lockClause('share'));
    }

    #[Test]
    public function upsertClauseEmitsOnConflictDoUpdateWithExcluded(): void
    {
        self::assertSame(
            ' ON CONFLICT ("id") DO UPDATE SET "name" = EXCLUDED."name", "age" = EXCLUDED."age"',
            (new PostgresSqlDialect())->upsertClause(['id'], ['name', 'age']),
        );
    }

    #[Test]
    public function upsertClauseDoesNothingWhenThereIsNothingToUpdate(): void
    {
        self::assertSame(
            ' ON CONFLICT ("email", "tenant") DO NOTHING',
            (new PostgresSqlDialect())->upsertClause(['email', 'tenant'], []),
        );
    }

    #[Test]
    public function upsertClauseRejectsAConflictColumnOutsideTheGrammar(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new PostgresSqlDialect())->upsertClause(['id) DO NOTHING; DROP TABLE t; --'], ['name']);
    }

    #[Test]
    public function upsertClauseRejectsAnUpdateColumnOutsideTheGrammar(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new PostgresSqlDialect())->upsertClause(['id'], ['name = 1, role']);
    }
}
