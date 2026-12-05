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
use Middag\Framework\Database\PrefixingSqlDialect;
use Middag\Framework\Database\StandardSqlDialect;
use Middag\Framework\Persistence\Collection;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Tests\Persistence\Fixture\Writer;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A qualified column whose table segment is a known table of the query (the
 * base table or a joined table, by logical name) is mapped through the dialect
 * like FROM and JOIN are, as Laravel prefixes qualified columns. Aliases stay
 * as written.
 *
 * @internal
 */
#[CoversClass(QueryBuilder::class)]
final class QueryBuilderQualifiedTableTest extends TestCase
{
    private PdoConnectionAdapter $connection;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE mdl_writers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $pdo->exec('CREATE TABLE mdl_books (id INTEGER PRIMARY KEY AUTOINCREMENT, writer_id INTEGER, title TEXT)');
        $pdo->exec("INSERT INTO mdl_writers (name) VALUES ('Ada'), ('Linus')");
        $pdo->exec("INSERT INTO mdl_books (writer_id, title) VALUES (1, 'Analytical'), (1, 'Notes'), (2, 'Kernel')");

        $this->connection = new PdoConnectionAdapter($pdo, new PrefixingSqlDialect(new StandardSqlDialect(), 'mdl_'));
        Model::setConnection($this->connection);
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function aQualifiedColumnOfTheBaseTableCarriesThePhysicalName(): void
    {
        $query = QueryBuilder::on($this->connection, 'writers')
            ->select('writers.name', 'writers.*')
            ->where('writers.id', '>', 0)
            ->orderBy('writers.id')
            ->groupBy('writers.id', 'writers.name')
            ->having('writers.id', '>', 0);

        self::assertSame(
            'SELECT "mdl_writers"."name", "mdl_writers".* FROM "mdl_writers" WHERE "mdl_writers"."id" > ? '
            . 'GROUP BY "mdl_writers"."id", "mdl_writers"."name" HAVING "mdl_writers"."id" > ? ORDER BY "mdl_writers"."id" asc',
            $query->toSql(),
        );
        self::assertSame(['Ada', 'Linus'], array_column($query->get(), 'name'));
    }

    #[Test]
    public function aJoinedTableAndItsOnClauseCarryThePhysicalName(): void
    {
        $query = QueryBuilder::on($this->connection, 'writers')
            ->join('books', 'books.writer_id', '=', 'writers.id')
            ->whereColumn('books.writer_id', '=', 'writers.id')
            ->orWhere('books.title', 'Notes')
            ->orderBy('books.id');

        self::assertSame(
            'SELECT * FROM "mdl_writers" INNER JOIN "mdl_books" ON "mdl_books"."writer_id" = "mdl_writers"."id" '
            . 'WHERE "mdl_books"."writer_id" = "mdl_writers"."id" OR "mdl_books"."title" = ? ORDER BY "mdl_books"."id" asc',
            $query->toSql(),
        );
        self::assertCount(3, $query->get());
    }

    #[Test]
    public function aNestedWhereSeesTheJoinedTablesOfItsParent(): void
    {
        $query = QueryBuilder::on($this->connection, 'writers')
            ->join('books', 'books.writer_id', '=', 'writers.id')
            ->where(static function (QueryBuilder $group): void {
                $group->where('books.title', 'Notes')->orWhere('writers.name', 'Linus');
            });

        self::assertStringContainsString('WHERE ("mdl_books"."title" = ? OR "mdl_writers"."name" = ?)', $query->toSql());
        self::assertCount(2, $query->get());
    }

    #[Test]
    public function anAliasStaysAsWrittenAndItsTableIsNotMappedTwice(): void
    {
        $query = QueryBuilder::on($this->connection, 'writers')
            ->join('books as b', 'b.writer_id', '=', 'writers.id')
            ->where('b.title', 'Notes');

        self::assertSame(
            'SELECT * FROM "mdl_writers" INNER JOIN "mdl_books" "b" ON "b"."writer_id" = "mdl_writers"."id" WHERE "b"."title" = ?',
            $query->toSql(),
        );
        self::assertCount(1, $query->get());
    }

    #[Test]
    public function anUnknownQualifierIsLeftAlone(): void
    {
        $sql = QueryBuilder::on($this->connection, 'writers')->where('mdl_writers.id', 1)->toSql();

        self::assertSame('SELECT * FROM "mdl_writers" WHERE "mdl_writers"."id" = ?', $sql);
    }

    #[Test]
    public function updateAndDeleteQualifyWithThePhysicalName(): void
    {
        $query = QueryBuilder::on($this->connection, 'books')->where('books.id', 3);

        self::assertSame(1, $query->update(['title' => 'Kernel 2']));
        self::assertSame(1, $query->delete());
    }

    #[Test]
    public function chunkAndLazyOnAModelWorkUnderAPrefixingDialect(): void
    {
        $names = [];
        Writer::query()->chunk(1, static function (Collection $batch) use (&$names): void {
            foreach ($batch as $row) {
                $names[] = $row->name;
            }
        });

        self::assertSame(['Ada', 'Linus'], $names);

        $lazy = [];
        foreach (Writer::query()->lazy(1) as $row) {
            $lazy[] = $row->name;
        }

        self::assertSame(['Ada', 'Linus'], $lazy);
    }

    #[Test]
    public function chunkOnAModelJoinWorksUnderAPrefixingDialect(): void
    {
        $names = [];
        Writer::query()
            ->select('writers.name')
            ->join('books', 'books.writer_id', '=', 'writers.id')
            ->chunk(2, static function (Collection $batch) use (&$names): void {
                foreach ($batch as $row) {
                    $names[] = $row->name;
                }
            });

        self::assertSame(['Ada', 'Ada', 'Linus'], $names);
    }

    #[Test]
    public function anAliasedJoinIsNotAKnownTableOfTheQuery(): void
    {
        $sql = QueryBuilder::on($this->connection, 'writers')
            ->join('books b', 'b.writer_id', '=', 'writers.id')
            ->where('b.title', 'Notes')
            ->where('books.title', 'Notes')
            ->toSql();

        // The alias is written as it is; the logical name of an aliased join is
        // not reachable, so it is not mapped through the dialect either.
        self::assertStringContainsString('"b"."title" = ?', $sql);
        self::assertStringContainsString('"books"."title" = ?', $sql);
        self::assertStringNotContainsString('"mdl_b"', $sql);
        self::assertStringNotContainsString('"mdl_books"."title"', $sql);
    }

    #[Test]
    public function valueAndPluckReadAQualifiedColumnUnderItsBareName(): void
    {
        $query = QueryBuilder::on($this->connection, 'writers')->orderBy('writers.id');

        self::assertSame('Ada', $query->value('writers.name'));
        self::assertSame(['Ada', 'Linus'], $query->pluck('writers.name'));
        self::assertSame([1 => 'Ada', 2 => 'Linus'], $query->pluck('writers.name', 'writers.id'));
    }

    #[Test]
    public function valueAndPluckReadAnAliasedColumnUnderItsAlias(): void
    {
        $query = QueryBuilder::on($this->connection, 'writers')->orderBy('id');

        self::assertSame('Ada', $query->value('writers.name AS author'));
        self::assertSame(['Ada', 'Linus'], $query->pluck('name author'));
        self::assertSame(['Ada' => 1, 'Linus' => 2], $query->pluck('id', 'writers.name AS n'));
    }

    #[Test]
    public function theOrderOfAUnionUsesTheUnqualifiedColumn(): void
    {
        $query = QueryBuilder::on($this->connection, 'writers')
            ->select('writers.name')
            ->union(QueryBuilder::for('mdl_books')->select('title'))
            ->orderBy('writers.name', 'desc');

        self::assertStringEndsWith('ORDER BY "name" desc', $query->toSql());
        self::assertSame(['Notes', 'Linus', 'Kernel', 'Analytical', 'Ada'], array_column($query->get(), 'name'));
    }

    #[Test]
    public function theOrderWithoutAUnionKeepsItsQualifier(): void
    {
        $sql = QueryBuilder::on($this->connection, 'writers')->orderBy('writers.name')->toSql();

        self::assertStringEndsWith('ORDER BY "mdl_writers"."name" asc', $sql);
    }
}
