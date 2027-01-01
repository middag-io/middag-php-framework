<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Matrix;

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Enum\Capability;
use Middag\Framework\Database\MysqlSqlDialect;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\PostgresSqlDialect;
use Middag\Framework\Database\PrefixingSqlDialect;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\StandardSqlDialect;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\Framework\Persistence\Query\Expression;
use Middag\Framework\Persistence\Query\QueryBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The query builder and the PDO adapter against a real server: the SQL each
 * dialect emits has to run, not only match a string. Skipped without
 * MIDDAG_TEST_DSN.
 *
 * @internal
 */
final class QueryBuilderMatrixTest extends TestCase
{
    private const string TABLE = 'middag_matrix_people';

    private ConnectionAdapterInterface $connection;

    protected function setUp(): void
    {
        MatrixConnection::requireDsn();

        $this->connection = new PdoConnectionAdapter(MatrixConnection::pdo());
        $ddl = new DbalSchemaBuilderAdapter(MatrixConnection::dbal());
        $ddl->dropTable(self::TABLE);
        $ddl->createTable([
            'name' => self::TABLE,
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'email', 'type' => 'varchar', 'length' => 120, 'notnull' => true],
                ['name' => 'name', 'type' => 'varchar', 'length' => 120, 'notnull' => true],
                ['name' => 'age', 'type' => 'int'],
            ],
            'indexes' => [['name' => 'uq_email', 'fields' => ['email'], 'unique' => true]],
        ]);
    }

    protected function tearDown(): void
    {
        if (MatrixConnection::dsn() !== null) {
            (new DbalSchemaBuilderAdapter(MatrixConnection::dbal()))->dropTable(self::TABLE);
        }
    }

    #[Test]
    public function theDialectFollowsTheServerDriver(): void
    {
        $expected = match (MatrixConnection::driver()) {
            'mysql' => MysqlSqlDialect::class,
            'pgsql' => PostgresSqlDialect::class,
            default => StandardSqlDialect::class,
        };

        self::assertInstanceOf($expected, $this->connection->dialect());
    }

    #[Test]
    public function insertGetIdReturnsAnIncreasingKeyOnEveryEngine(): void
    {
        $first = $this->people()->insertGetId(['email' => 'a@x.test', 'name' => 'Ana', 'age' => 30]);
        $second = $this->people()->insertGetId(['email' => 'b@x.test', 'name' => 'Bob', 'age' => 40]);

        self::assertGreaterThan(0, $first);
        self::assertGreaterThan($first, $second);
    }

    #[Test]
    public function aRecordInsertIntoATableWithNoIdColumnDoesNotFail(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS middag_matrix_noid');
        $this->connection->execute('CREATE TABLE middag_matrix_noid (code VARCHAR(10) NOT NULL)');

        try {
            self::assertGreaterThanOrEqual(0, $this->connection->insert('middag_matrix_noid', ['code' => 'x']));
        } finally {
            $this->connection->execute('DROP TABLE middag_matrix_noid');
        }
    }

    #[Test]
    public function aRecordInsertReturnsTheGeneratedKeyWhateverTheKeyColumnIsCalled(): void
    {
        if (MatrixConnection::driver() !== 'pgsql') {
            self::markTestSkipped('Serial and identity key lookup is PostgreSQL specific.');
        }

        $this->connection->execute('DROP TABLE IF EXISTS middag_matrix_books');
        $this->connection->execute('DROP TABLE IF EXISTS middag_matrix_ident');
        $this->connection->execute('CREATE TABLE middag_matrix_books (book_id SERIAL PRIMARY KEY, title VARCHAR(20) NOT NULL)');
        $this->connection->execute('CREATE TABLE middag_matrix_ident (ident_key BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, title VARCHAR(20) NOT NULL)');

        try {
            $first = $this->connection->insert('middag_matrix_books', ['title' => 'a']);
            $second = $this->connection->insert('middag_matrix_books', ['title' => 'b']);
            self::assertGreaterThan(0, $first);
            self::assertGreaterThan($first, $second);

            $identity = $this->connection->insert('middag_matrix_ident', ['title' => 'a']);
            self::assertGreaterThan(0, $identity);
            self::assertGreaterThan($identity, $this->connection->insert('middag_matrix_ident', ['title' => 'b']));

            // A table prefix from the dialect reaches the key lookup too.
            $this->connection->execute('DROP TABLE IF EXISTS mx_middag_matrix_books');
            $this->connection->execute('CREATE TABLE mx_middag_matrix_books (book_id SERIAL PRIMARY KEY, title VARCHAR(20) NOT NULL)');
            $prefixed = new PdoConnectionAdapter(MatrixConnection::pdo(), new PrefixingSqlDialect(new PostgresSqlDialect(), 'mx_'));
            self::assertSame(1, $prefixed->insert('middag_matrix_books', ['title' => 'a']));

            // Inside a transaction, a table with no generated key must not abort it.
            $this->connection->transaction(function (): void {
                $this->connection->execute('DROP TABLE IF EXISTS middag_matrix_plain');
                $this->connection->execute('CREATE TABLE middag_matrix_plain (code VARCHAR(10) PRIMARY KEY)');
                self::assertSame(0, $this->connection->insert('middag_matrix_plain', ['code' => 'x']));
                self::assertSame(0, $this->people()->count());
            });
        } finally {
            $this->connection->execute('DROP TABLE IF EXISTS mx_middag_matrix_books');
            $this->connection->execute('DROP TABLE IF EXISTS middag_matrix_books');
            $this->connection->execute('DROP TABLE IF EXISTS middag_matrix_ident');
            $this->connection->execute('DROP TABLE IF EXISTS middag_matrix_plain');
        }
    }

    #[Test]
    public function aRecordInsertThatWritesItsOwnKeyReturnsItWithoutAbortingTheTransaction(): void
    {
        if (MatrixConnection::driver() !== 'pgsql') {
            self::markTestSkipped('Serial key lookup is PostgreSQL specific.');
        }

        $this->connection->execute('DROP TABLE IF EXISTS middag_matrix_books');
        $this->connection->execute('CREATE TABLE middag_matrix_books (book_id SERIAL PRIMARY KEY, title VARCHAR(20) NOT NULL)');

        // A new session: the table's sequence was never advanced in it.
        $fresh = new PdoConnectionAdapter(MatrixConnection::pdo(), new PostgresSqlDialect());

        try {
            $fresh->transaction(static function () use ($fresh): void {
                self::assertSame(7, $fresh->insert('middag_matrix_books', ['book_id' => 7, 'title' => 'a']));
                self::assertSame(1, QueryBuilder::on($fresh, 'middag_matrix_books')->count());
            });
        } finally {
            $this->connection->execute('DROP TABLE IF EXISTS middag_matrix_books');
        }
    }

    #[Test]
    public function theTotalOfADecimalIsExact(): void
    {
        if (MatrixConnection::driver() === 'sqlite') {
            self::markTestSkipped('SQLite has no exact number.');
        }

        $this->connection->execute('DROP TABLE IF EXISTS middag_matrix_totals');
        $this->connection->execute('CREATE TABLE middag_matrix_totals (id INTEGER NOT NULL PRIMARY KEY, amount DECIMAL(20, 2) NOT NULL)');

        try {
            $builder = static fn (): QueryBuilder => QueryBuilder::on(new PdoConnectionAdapter(MatrixConnection::pdo()), 'middag_matrix_totals');
            $builder()->insert(['id' => 1, 'amount' => '123456789012345678.10']);
            $builder()->insert(['id' => 2, 'amount' => '0.20']);

            self::assertSame('123456789012345678.30', $builder()->sum('amount'));
            self::assertStringStartsWith('61728394506172839.15', (string) $builder()->avg('amount'));
            self::assertSame(3, $builder()->sum('id'));
        } finally {
            $this->connection->execute('DROP TABLE IF EXISTS middag_matrix_totals');
        }
    }

    #[Test]
    public function reservedWordsAndMixedCaseNamesAreQuotedAndReachable(): void
    {
        $q = static fn (string $name): string => MatrixConnection::driver() === 'mysql' ? '`' . $name . '`' : '"' . $name . '"';
        $table = 'middag_matrix_reserved';

        $this->connection->execute('DROP TABLE IF EXISTS ' . $table);
        $this->connection->execute(sprintf(
            'CREATE TABLE %s (id INTEGER NOT NULL PRIMARY KEY, %s VARCHAR(20), %s INTEGER, %s INTEGER, %s VARCHAR(20), %s INTEGER)',
            $table,
            $q('user'),
            $q('order'),
            $q('group'),
            $q('key'),
            $q('createdAt'),
        ));

        try {
            $builder = static fn (): QueryBuilder => QueryBuilder::on(
                new PdoConnectionAdapter(MatrixConnection::pdo()),
                $table,
            );

            $builder()->insert(['id' => 1, 'user' => 'alice', 'order' => 3, 'group' => 1, 'key' => 'k1', 'createdAt' => 10]);
            $builder()->insert(['id' => 2, 'user' => 'bob', 'order' => 1, 'group' => 1, 'key' => 'k2', 'createdAt' => 20]);

            self::assertSame([['id' => 1, 'user' => 'alice']], $builder()->select('id', 'user')->where('id', 1)->get());
            self::assertSame(1, $builder()->where('user', 'alice')->count());
            self::assertSame(['bob', 'alice'], $builder()->orderBy('order')->pluck('user'));
            self::assertSame(['k1', 'k2'], $builder()->orderBy('key')->pluck('key'));
            self::assertSame(['alice', 'bob'], $builder()->orderBy('createdAt')->pluck('user'));
            self::assertSame(1, $builder()->where('createdAt', '>', 15)->count());
            self::assertSame([['group' => 1]], $builder()->select('group')->groupBy('group')->having(new Expression('COUNT(*)'), '>', 1)->get());
            self::assertSame(1, $builder()->where('id', 2)->update(['order' => 7, 'createdAt' => 30]));
            self::assertSame([7], $builder()->where('id', 2)->pluck('order'));
            self::assertSame(10, $builder()->sum('order'));
            $builder()->upsert([['id' => 1, 'user' => 'carol', 'order' => 9]], 'id', ['user', 'order']);
            self::assertSame(['carol'], $builder()->where('id', 1)->pluck('user'));
            self::assertSame(['carol'], array_column($builder()->orderBy('id')->limit(1)->get(), 'user'));
        } finally {
            $this->connection->execute('DROP TABLE IF EXISTS ' . $table);
        }
    }

    #[Test]
    public function whereOrderLimitAndOffsetOnlyRun(): void
    {
        $this->seed(5);

        self::assertSame(['p2', 'p3'], $this->people()->orderBy('name')->limit(2)->offset(1)->pluck('name'));
        self::assertSame(['p4', 'p5'], $this->people()->orderBy('name')->offset(3)->pluck('name'), 'offset without a limit');
        self::assertSame(['p5'], $this->people()->where('age', '>=', 50)->pluck('name'));
        self::assertSame(2, $this->people()->where(static function (QueryBuilder $q): void {
            $q->where('age', 10)->orWhere('age', 20);
        })->count());
    }

    #[Test]
    public function upsertInsertsThenUpdatesOnTheUniqueKey(): void
    {
        $builder = $this->people();
        $builder->upsert([['email' => 'u@x.test', 'name' => 'First', 'age' => 1]], 'email', ['name', 'age']);
        $this->people()->upsert([['email' => 'u@x.test', 'name' => 'Second', 'age' => 2]], 'email', ['name', 'age']);

        $row = $this->people()->where('email', 'u@x.test')->first();
        self::assertNotNull($row);
        self::assertSame('Second', $row['name']);
        self::assertSame(1, $this->people()->count());
    }

    #[Test]
    public function paginateCountsAndSlices(): void
    {
        $this->seed(5);

        $page = $this->people()->orderBy('name')->paginate(2, 2);

        self::assertSame(5, $page->total());
        self::assertCount(2, $page->items());
    }

    #[Test]
    public function countAndPaginateCountGroupsWhenTheQueryIsGrouped(): void
    {
        $this->seed(5);
        $this->people()->insert(['email' => 'dup@x.test', 'name' => 'p1', 'age' => 99]);

        $grouped = $this->people()->select('name')->groupBy('name');

        self::assertSame(5, $grouped->count());
        self::assertSame(5, $grouped->clone()->orderBy('name')->paginate(1, 2)->total());
        self::assertSame(1, $this->people()->select('name')->groupBy('name')->having(new Expression('COUNT(*)'), '>', 1)->count());
    }

    #[Test]
    public function aUnionWithOrderedAndLimitedPartsRunsOnEveryEngine(): void
    {
        $this->seed(4);

        $top = $this->people()->select('name')->orderBy('age', 'desc')->limit(1);
        $union = $this->people()->select('name')->where('age', 10)->union($top);

        self::assertSame(['p1', 'p4'], array_column($union->clone()->orderBy('name')->get(), 'name'));
        self::assertSame('p4', $union->clone()->orderBy('name', 'desc')->first()['name'] ?? null);
        self::assertSame(2, $union->count());
    }

    #[Test]
    public function updateAndDeleteReportAffectedRows(): void
    {
        $this->seed(3);

        self::assertSame(2, $this->people()->where('age', '>=', 20)->update(['name' => 'changed']));
        self::assertSame(2, $this->people()->where('name', 'changed')->delete());
        self::assertSame(1, $this->people()->count());
    }

    #[Test]
    public function aRowLockRunsInsideATransactionWhereTheEngineHasOne(): void
    {
        $this->seed(1);

        $name = $this->connection->transaction(function (): ?string {
            $builder = $this->people()->where('email', 'e1@x.test');

            if ($this->connection->supports(Capability::RowLock)) {
                $builder->lockForUpdate();
            }

            return $builder->first()['name'] ?? null;
        });

        self::assertSame('p1', $name);
    }

    #[Test]
    public function aSharedAndAnExclusiveRowLockRunOnEveryEngine(): void
    {
        $this->seed(1);

        $names = $this->connection->transaction(fn (): array => [
            $this->people()->where('email', 'e1@x.test')->sharedLock()->first()['name'] ?? null,
            $this->people()->where('email', 'e1@x.test')->lockForUpdate()->first()['name'] ?? null,
        ]);

        self::assertSame(['p1', 'p1'], $names);
    }

    /**
     * The clause reaches the server: another connection that asks for the same row
     * is refused while the first one holds it.
     */
    #[Test]
    public function aLockedRowIsKeptFromAnotherConnection(): void
    {
        if (!$this->connection->supports(Capability::RowLock)) {
            self::markTestSkipped('The engine has no row locks.');
        }

        $this->seed(1);
        $another = MatrixConnection::dbal();
        $table = $this->connection->dialect()->table('middag_matrix_people');

        try {
            $seen = $this->connection->transaction(function () use ($another, $table): array {
                $skip = " WHERE email = 'e1@x.test' FOR UPDATE SKIP LOCKED";
                $free = count($another->fetchAllAssociative('SELECT name FROM ' . $table . $skip));
                $this->people()->where('email', 'e1@x.test')->lockForUpdate()->first();

                return [$free, count($another->fetchAllAssociative('SELECT name FROM ' . $table . $skip))];
            });
        } finally {
            $another->close();
        }

        self::assertSame([1, 0], $seen);
    }

    #[Test]
    public function aDeleteWithALimitRemovesThatManyOrIsRefused(): void
    {
        $this->seed(3);

        if (!$this->connection->supports(Capability::UpdateLimit)) {
            $this->expectException(LogicException::class);
        }

        self::assertSame(1, $this->people()->where('email', '<>', '')->orderBy('email')->limit(1)->delete());
        self::assertSame(2, $this->people()->count());
    }

    #[Test]
    public function anUpdateWithALimitChangesThatManyOrIsRefused(): void
    {
        $this->seed(3);

        if (!$this->connection->supports(Capability::UpdateLimit)) {
            $this->expectException(LogicException::class);
        }

        self::assertSame(1, $this->people()->where('email', '<>', '')->limit(1)->update(['name' => 'one']));
    }

    #[Test]
    public function aFailedStatementIsWrappedInAPersistenceException(): void
    {
        $this->expectException(MiddagPersistenceException::class);
        $this->connection->execute('SELECT * FROM middag_matrix_missing_table');
    }

    #[Test]
    public function s5RefusalsHoldOnARealServer(): void
    {
        $this->seed(2);

        try {
            $this->connection->delete(self::TABLE, []);
            self::fail('delete([]) must be refused');
        } catch (MiddagPersistenceException) {
            self::assertSame(2, $this->people()->count());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->people()->where('age', 'LIKE; DROP TABLE ' . self::TABLE . ' --', 1)->get();
    }

    #[Test]
    public function aQualifiedOrderAfterAUnionRunsAndValueAndPluckReadAQualifiedColumn(): void
    {
        $this->people()->insert(['email' => 'a@x.test', 'name' => 'Ana', 'age' => 30]);
        $this->people()->insert(['email' => 'b@x.test', 'name' => 'Bob', 'age' => 40]);

        $table = self::TABLE;
        $union = $this->people()
            ->select($table . '.name')
            ->where('age', 30)
            ->union($this->people()->select($table . '.name')->where('age', 40))
            ->orderBy($table . '.name', 'desc');

        self::assertSame(['Bob', 'Ana'], array_column($union->get(), 'name'));
        self::assertSame('Ana', $this->people()->orderBy('id')->value($table . '.name'));
        self::assertSame(['Ana', 'Bob'], $this->people()->orderBy('id')->pluck($table . '.name'));
    }

    private function people(): QueryBuilder
    {
        return QueryBuilder::on($this->connection, self::TABLE);
    }

    private function seed(int $count): void
    {
        for ($i = 1; $i <= $count; ++$i) {
            $this->people()->insert(['email' => 'e' . $i . '@x.test', 'name' => 'p' . $i, 'age' => $i * 10]);
        }
    }
}
