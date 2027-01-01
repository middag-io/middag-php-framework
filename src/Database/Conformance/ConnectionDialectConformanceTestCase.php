<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Conformance;

use LogicException;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Enum\Capability;
use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\Framework\Persistence\Query\QueryBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * The connection and dialect conformance kit (FW-017, FW-024): every host that
 * implements {@see ConnectionAdapterInterface} (Moodle DML, `$wpdb`, PDO)
 * extends this class in its own test suite and returns its adapter.
 *
 * It asserts what the persistence layer relies on: `execute()`, `fetch()` and
 * `fetchAll()` with bound parameters; `execute()` returns the number of rows
 * the driver reports as affected (0 for no match and for DDL), also inside a
 * transaction, so a guarded `UPDATE ... WHERE ... IS NULL` can serve as a
 * claim; `transaction()` commits, rolls back
 * and rethrows the same `Throwable`, and never returns as if it had saved when
 * a failed statement that the work caught left nothing saved; `supports()` answers a boolean for every
 * capability and never claims a row lock or an upsert its dialect cannot write;
 * and the dialect's `quoteIdentifier()`, `inClause()`, `limitOffset()` and `upsertClause()` build SQL
 * that runs against the connection. The kit creates and drops one scratch table
 * through `dialect()->table()`.
 *
 * The kit keeps the two names of that table apart: raw SQL uses the physical
 * name `dialect()->table()` returns (a Moodle dialect returns `{name}`, a
 * prefixing dialect returns `prefix_name`), and the query builder takes the
 * logical name, because {@see QueryBuilder} maps it through the dialect itself.
 *
 * @api
 */
abstract class ConnectionDialectConformanceTestCase extends TestCase
{
    private const string TABLE = 'middag_kit_items';

    private ?ConnectionAdapterInterface $connection = null;

    protected function setUp(): void
    {
        $this->connection = $this->createConnection();
        $this->connection->execute('DROP TABLE IF EXISTS ' . $this->table());
        $this->connection->execute(
            'CREATE TABLE ' . $this->table() . ' (id INTEGER NOT NULL PRIMARY KEY, name VARCHAR(50) NOT NULL, escalated_at INTEGER NULL)',
        );
    }

    protected function tearDown(): void
    {
        $this->connection?->execute('DROP TABLE IF EXISTS ' . $this->table());
        $this->connection = null;
    }

    #[Test]
    final public function executeFetchAndFetchAllBindParameters(): void
    {
        $connection = $this->connection();
        $table = $this->table();

        $this->assertSame(1, $connection->execute("INSERT INTO {$table} (id, name) VALUES (:id, :name)", ['id' => 1, 'name' => 'one']));
        $this->assertSame(1, $connection->execute("INSERT INTO {$table} (id, name) VALUES (?, ?)", [2, "t'wo; --"]));

        $row = $connection->fetch("SELECT id, name FROM {$table} WHERE id = :id", ['id' => 2]);
        $this->assertNotNull($row);
        $this->assertSame("t'wo; --", $row['name']);
        $this->assertNull($connection->fetch("SELECT id FROM {$table} WHERE id = :id", ['id' => 99]));

        $rows = $connection->fetchAll("SELECT id FROM {$table} WHERE id >= ? ORDER BY id", [1]);
        $this->assertSame([1, 2], array_map(static fn (array $r): int => (int) $r['id'], $rows));
        $this->assertSame([], $connection->fetchAll("SELECT id FROM {$table} WHERE id > ?", [99]));
    }

    #[Test]
    final public function executeReturnsTheAffectedRowCount(): void
    {
        $connection = $this->connection();
        $table = $this->table();

        foreach ([1, 2, 3, 4] as $id) {
            $connection->execute("INSERT INTO {$table} (id, name) VALUES (?, ?)", [$id, 'n' . $id]);
        }

        $this->assertSame(3, $connection->execute("UPDATE {$table} SET name = :name WHERE id <= :id", ['name' => 'changed', 'id' => 3]), 'UPDATE of n rows returns n.');
        $this->assertSame(0, $connection->execute("UPDATE {$table} SET name = :name WHERE id > :id", ['name' => 'none', 'id' => 99]), 'UPDATE of no row returns 0.');
        $this->assertSame(0, $connection->execute("DELETE FROM {$table} WHERE id > :id", ['id' => 99]), 'DELETE of no row returns 0.');
        $this->assertSame(2, $connection->execute("DELETE FROM {$table} WHERE id >= :id", ['id' => 3]), 'DELETE of n rows returns n.');
    }

    #[Test]
    final public function aGuardedUpdateClaimsTheRowOnce(): void
    {
        $connection = $this->connection();
        $table = $this->table();
        $connection->execute("INSERT INTO {$table} (id, name) VALUES (1, 'claim')");
        $claim = "UPDATE {$table} SET escalated_at = :now WHERE id = :id AND escalated_at IS NULL";

        $this->assertSame(1, $connection->execute($claim, ['now' => 1000, 'id' => 1]), 'The first claim affects the row.');
        $this->assertSame(0, $connection->execute($claim, ['now' => 2000, 'id' => 1]), 'The second claim affects no row.');
    }

    #[Test]
    final public function updateOrInsertOfAnIdenticalRowSucceedsWithoutASecondRow(): void
    {
        $connection = $this->connection();
        $table = $this->table();
        $connection->execute("INSERT INTO {$table} (id, name) VALUES (1, 'same')");

        $result = QueryBuilder::on($connection, self::TABLE)->updateOrInsert(['id' => 1], ['name' => 'same']);

        $this->assertTrue($result, 'An existing row that already holds the values is a success.');
        $this->assertSame(1, $this->rowCount(), 'No second row is inserted.');
    }

    #[Test]
    final public function aGuardedUpdateClaimsTheRowOnceInsideATransaction(): void
    {
        $connection = $this->connection();
        $table = $this->table();
        $connection->execute("INSERT INTO {$table} (id, name) VALUES (1, 'claim')");
        $claim = "UPDATE {$table} SET escalated_at = :now WHERE id = :id AND escalated_at IS NULL";

        $counts = $connection->transaction(static fn (ConnectionAdapterInterface $c): array => [
            $c->execute($claim, ['now' => 1000, 'id' => 1]),
            $c->execute($claim, ['now' => 2000, 'id' => 1]),
        ]);

        $this->assertSame([1, 0], $counts);
    }

    #[Test]
    final public function ddlReturnsZero(): void
    {
        $connection = $this->connection();
        $scratch = $connection->dialect()->table('middag_kit_ddl');

        $connection->execute('DROP TABLE IF EXISTS ' . $scratch);
        // A DML first: a driver that keeps the last DML count must not report it for DDL.
        $this->assertSame(2, $connection->execute('INSERT INTO ' . $this->table() . " (id, name) VALUES (1, 'a'), (2, 'b')"));

        try {
            $this->assertSame(0, $connection->execute('CREATE TABLE ' . $scratch . ' (id INTEGER NOT NULL PRIMARY KEY)'), 'CREATE TABLE returns 0.');
            $this->assertSame(0, $connection->execute('DROP TABLE ' . $scratch), 'DROP TABLE returns 0.');
        } finally {
            $connection->execute('DROP TABLE IF EXISTS ' . $scratch);
        }
    }

    #[Test]
    final public function transactionCommitsAndReturnsTheResult(): void
    {
        $connection = $this->connection();
        $table = $this->table();

        $result = $connection->transaction(static function (ConnectionAdapterInterface $c) use ($table): string {
            $c->execute("INSERT INTO {$table} (id, name) VALUES (1, 'committed')");

            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertSame(1, $this->rowCount());
    }

    #[Test]
    final public function transactionRollsBackAndRethrowsTheSameThrowable(): void
    {
        $connection = $this->connection();
        $table = $this->table();
        $failure = new RuntimeException('boom');

        try {
            $connection->transaction(static function (ConnectionAdapterInterface $c) use ($table, $failure): never {
                $c->execute("INSERT INTO {$table} (id, name) VALUES (1, 'rolled back')");

                throw $failure;
            });
            $this->fail('transaction() swallowed the exception.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame($failure, $runtimeException);
        }

        $this->assertSame(0, $this->rowCount());
    }

    #[Test]
    final public function transactionNeverReportsAsSavedWhatAFailedStatementUndid(): void
    {
        $connection = $this->connection();
        $table = $this->table();
        $insert = "INSERT INTO {$table} (id, name) VALUES (:id, 'row')";

        // With and without a statement after the failed one: some servers
        // refuse the next statement, and others only undo everything at the end.
        foreach ([[1], [1, 2]] as $ids) {
            $returned = true;

            try {
                $connection->transaction(static function (ConnectionAdapterInterface $c) use ($insert, $ids): void {
                    $c->execute($insert, ['id' => 1]);

                    try {
                        $c->execute($insert, ['id' => 1]);
                    } catch (Throwable) {
                        // What this clause is about: the work goes on as if nothing had failed.
                    }

                    foreach (array_slice($ids, 1) as $id) {
                        $c->execute($insert, ['id' => $id]);
                    }
                });
            } catch (Throwable) {
                $returned = false;
            }

            $saved = array_map(static fn (array $row): int => (int) $row['id'], $connection->fetchAll("SELECT id FROM {$table} ORDER BY id"));

            $this->assertSame($returned ? $ids : [], $saved, $returned ? 'transaction() returned, and the work is not saved.' : 'transaction() threw, and part of the work is saved.');
            $connection->execute("DELETE FROM {$table}");
        }
    }

    #[Test]
    final public function aRepeatedKeyHasAnErrorOfItsOwnWithNoTextOfTheDatabase(): void
    {
        $connection = $this->connection();
        $table = $this->table();
        $connection->execute("INSERT INTO {$table} (id, name) VALUES (4242, 'one')");

        try {
            $connection->execute("INSERT INTO {$table} (id, name) VALUES (4242, 'two')");
            $this->fail('A repeated key was accepted.');
        } catch (MiddagDuplicateRecordException $duplicate) {
            $this->assertStringNotContainsString('4242', $duplicate->getMessage(), 'The message names no value.');
            $this->assertStringNotContainsStringIgnoringCase('constraint', $duplicate->getMessage());
            $this->assertStringNotContainsStringIgnoringCase('duplicate entry', $duplicate->getMessage());
        }

        try {
            $connection->execute("INSERT INTO {$table} (id, no_such_column) VALUES (4243, 'x')");
            $this->fail('A column that does not exist was accepted.');
        } catch (MiddagPersistenceException $failure) {
            $this->assertNotInstanceOf(MiddagDuplicateRecordException::class, $failure, 'Only a repeated key is a duplicate.');
        }

        $this->assertSame(1, $this->rowCount());
    }

    /**
     * MySQL and SQLite give one SQLSTATE to every broken constraint, so a
     * connection that reads only that code says that this record already exists.
     */
    #[Test]
    final public function aMissingRequiredValueIsNotARepeatedKey(): void
    {
        try {
            $this->connection()->execute('INSERT INTO ' . $this->table() . ' (id, name) VALUES (4244, NULL)');
            $this->fail('A NULL was accepted in a column that is NOT NULL.');
        } catch (MiddagPersistenceException $failure) {
            $this->assertNotInstanceOf(MiddagDuplicateRecordException::class, $failure, 'Only a repeated key is a duplicate.');
        }

        $this->assertSame(0, $this->rowCount());
    }

    #[Test]
    final public function supportsAnswersForEveryCapabilityAndNeverOverClaims(): void
    {
        $connection = $this->connection();

        foreach (Capability::cases() as $capability) {
            // Must answer, never throw, for every case the enum has.
            $connection->supports($capability);
            $this->addToAssertionCount(1);
        }

        if ($connection->supports(Capability::RowLock)) {
            $this->assertNotSame('', $connection->dialect()->lockClause('update'), 'RowLock is claimed but the dialect writes no lock clause.');
        }

        if ($connection->supports(Capability::Upsert)) {
            $this->assertNotSame('', $connection->dialect()->upsertClause(['id'], ['name']), 'Upsert is claimed but the dialect writes no clause.');
        }

        if ($connection->supports(Capability::UpdateLimit)) {
            $table = $this->table();
            $connection->execute("INSERT INTO {$table} (id, name) VALUES (?, ?)", [1, 'same']);
            $connection->execute("INSERT INTO {$table} (id, name) VALUES (?, ?)", [2, 'same']);

            $this->assertSame(1, $connection->execute("UPDATE {$table} SET name = ? WHERE name = ?" . $connection->dialect()->limitOffset(1, null), ['changed', 'same']), 'UpdateLimit is claimed but the limit clause changed more than one row.');
        }
    }

    #[Test]
    final public function aLimitedUpdateFollowsTheOrderOrRefusesIt(): void
    {
        $connection = $this->connection();
        $table = $this->table();

        foreach ([1, 2, 3] as $id) {
            $connection->execute("INSERT INTO {$table} (id, name) VALUES (?, ?)", [$id, 'same']);
        }

        $ordered = static fn (string $direction): QueryBuilder => QueryBuilder::on($connection, self::TABLE)->where('name', 'same')->orderBy('id', $direction)->limit(1);

        if (!$connection->supports(Capability::UpdateLimit)) {
            $this->expectException(LogicException::class);
            $ordered('desc')->update(['name' => 'changed']);

            return;
        }

        $this->assertSame(1, $ordered('desc')->update(['name' => 'last']));
        $this->assertSame(1, $ordered('asc')->update(['name' => 'first']));

        $names = array_column($connection->fetchAll("SELECT id, name FROM {$table} ORDER BY id"), 'name', 'id');
        $this->assertSame(['first', 'same', 'last'], array_values(array_map(strval(...), $names)), 'The order chose the row the limit changed.');
    }

    #[Test]
    final public function anUpdateOrDeleteWithAnOffsetOrAJoinIsRefusedBeforeItRuns(): void
    {
        $connection = $this->connection();
        $table = $this->table();
        $connection->execute("INSERT INTO {$table} (id, name) VALUES (1, 'kept')");

        $writes = [
            'update with offset' => static fn (): int => QueryBuilder::on($connection, self::TABLE)->where('name', 'kept')->limit(1)->offset(1)->update(['name' => 'changed']),
            'delete with offset' => static fn (): int => QueryBuilder::on($connection, self::TABLE)->where('name', 'kept')->offset(1)->delete(),
            'update with join' => static fn (): int => QueryBuilder::on($connection, self::TABLE)->join('kit_tags', 'kit_tags.item_id', '=', self::TABLE . '.id')->where('name', 'kept')->update(['name' => 'changed']),
            'delete with join' => static fn (): int => QueryBuilder::on($connection, self::TABLE)->join('kit_tags', 'kit_tags.item_id', '=', self::TABLE . '.id')->where('name', 'kept')->delete(),
        ];

        foreach ($writes as $write => $run) {
            try {
                $run();
                $this->fail($write . ' ran instead of throwing.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(['kept'], array_column($connection->fetchAll("SELECT name FROM {$table}"), 'name'), 'No refused write touched the table.');
    }

    #[Test]
    final public function theDialectQuotesTheTableAndBuildsAnInClauseThatRuns(): void
    {
        $connection = $this->connection();
        $table = $this->table();

        foreach ([1, 2, 3, 4] as $id) {
            $connection->execute("INSERT INTO {$table} (id, name) VALUES (?, ?)", [$id, 'n' . $id]);
        }

        [$sql, $params] = $connection->dialect()->inClause([2, 4]);
        $rows = $connection->fetchAll("SELECT id FROM {$table} WHERE id {$sql} ORDER BY id", $params);
        $this->assertSame([2, 4], array_map(static fn (array $r): int => (int) $r['id'], $rows));

        [$sql, $params] = $connection->dialect()->inClause([]);
        $this->assertSame([], $connection->fetchAll("SELECT id FROM {$table} WHERE id {$sql}", $params));
    }

    #[Test]
    final public function theDialectQuotesAnIdentifierThatStillNamesTheColumn(): void
    {
        $connection = $this->connection();
        $table = $this->table();
        $dialect = $connection->dialect();

        $connection->execute("INSERT INTO {$table} (id, name) VALUES (1, 'quoted')");

        $quotedName = $dialect->quoteIdentifier('name');
        $quotedId = $dialect->quoteIdentifier('id');
        $row = $connection->fetch("SELECT {$quotedName} FROM {$table} WHERE {$quotedId} = :id", ['id' => 1]);

        $this->assertNotNull($row);
        $this->assertSame('quoted', array_values($row)[0]);
    }

    #[Test]
    final public function theDialectBuildsRowLocksThatRunInATransaction(): void
    {
        $connection = $this->connection();

        if (!$connection->supports(Capability::RowLock)) {
            $this->markTestSkipped('The connection does not claim Capability::RowLock.');
        }

        $table = $this->table();
        $dialect = $connection->dialect();
        $connection->execute("INSERT INTO {$table} (id, name) VALUES (1, 'locked')");

        $names = $connection->transaction(static fn (ConnectionAdapterInterface $c): array => [
            $c->fetch("SELECT name FROM {$table} WHERE id = 1" . $dialect->lockClause('update'))['name'] ?? null,
            $c->fetch("SELECT name FROM {$table} WHERE id = 1" . $dialect->lockClause('share'))['name'] ?? null,
        ]);

        $this->assertSame(['locked', 'locked'], $names);
    }

    #[Test]
    final public function theDialectBuildsLimitAndOffsetThatRun(): void
    {
        $connection = $this->connection();
        $table = $this->table();
        $dialect = $connection->dialect();

        foreach ([1, 2, 3, 4, 5] as $id) {
            $connection->execute("INSERT INTO {$table} (id, name) VALUES (?, ?)", [$id, 'n' . $id]);
        }

        $ids = fn (?int $limit, ?int $offset): array => array_map(
            static fn (array $r): int => (int) $r['id'],
            $connection->fetchAll("SELECT id FROM {$table} ORDER BY id" . $dialect->limitOffset($limit, $offset)),
        );

        $this->assertSame([1, 2], $ids(2, null));
        $this->assertSame([2, 3], $ids(2, 1));
        $this->assertSame([4, 5], $ids(null, 3), 'offset without a limit');
        $this->assertSame([1, 2, 3, 4, 5], $ids(null, null));
    }

    #[Test]
    final public function theDialectBuildsAnUpsertThatInsertsThenUpdates(): void
    {
        $connection = $this->connection();
        $table = $this->table();
        $dialect = $connection->dialect();

        $connection->execute("INSERT INTO {$table} (id, name) VALUES (1, 'first')" . $dialect->upsertClause(['id'], ['name']));
        $connection->execute("INSERT INTO {$table} (id, name) VALUES (1, 'second')" . $dialect->upsertClause(['id'], ['name']));

        $row = $connection->fetch("SELECT name FROM {$table} WHERE id = 1");
        $this->assertNotNull($row);
        $this->assertSame('second', $row['name']);
        $this->assertSame(1, $this->rowCount());

        // An upsert with nothing to update keeps the stored row.
        $connection->execute("INSERT INTO {$table} (id, name) VALUES (1, 'third')" . $dialect->upsertClause(['id'], []));
        $row = $connection->fetch("SELECT name FROM {$table} WHERE id = 1");
        $this->assertNotNull($row);
        $this->assertSame('second', $row['name']);
    }

    /**
     * A new connection adapter over a database the kit may create a scratch table in.
     */
    abstract protected function createConnection(): ConnectionAdapterInterface;

    private function connection(): ConnectionAdapterInterface
    {
        return $this->connection ?? throw new RuntimeException('The connection is created in setUp().');
    }

    /**
     * The physical name of the scratch table, for raw SQL only. The query
     * builder takes the logical name, `self::TABLE`.
     */
    private function table(): string
    {
        return $this->connection?->dialect()->table(self::TABLE) ?? self::TABLE;
    }

    private function rowCount(): int
    {
        $row = $this->connection()->fetch('SELECT COUNT(*) AS c FROM ' . $this->table());

        return (int) ($row['c'] ?? -1);
    }
}
