<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database;

use Generator;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\Enum\Capability;
use Middag\Framework\Database\Internal\DriverFailure;
use Middag\Framework\Database\Internal\TransactionGuard;
use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Exception\MiddagPersistenceException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * PDO-backed ConnectionAdapter for standalone usage.
 *
 * Suitable for any ANSI-compatible RDBMS (MySQL, PostgreSQL, SQLite). Platform
 * adapters (Moodle, WordPress) wrap their native DB APIs instead. Reports the
 * conservative baseline through supports(): transactions, streaming and, on
 * MySQL, MariaDB and PostgreSQL, row locks; RETURNING/UPSERT/JSON/schema-diff are left to engine-specific adapters.
 *
 * The record helpers (insert, update, delete, find, findAll) bind every value
 * and check every identifier before building SQL: the table must be `table` or
 * `schema.table` and each column key a bare `[A-Za-z_][A-Za-z0-9_]*` name, or
 * an {@see \InvalidArgumentException} is thrown. Every checked name is then
 * quoted through the dialect's `quoteIdentifier()`. The raw-SQL methods (execute,
 * fetch, fetchAll, cursor) run the SQL they are given unchanged: never build
 * that SQL from user input; pass values as parameters.
 *
 * Inside {@see self::transaction()} the first statement that fails ends the
 * transaction, also when the work catches the exception. A transaction() inside
 * another one is part of it: both commit together, and its failure undoes both.
 * One that was begun on the PDO by hand is not known here, and refuses it.
 *
 * The message of a failure never has the text of the database. Its cause is a
 * PDOException with the SQLSTATE and the names, and with no value of a row.
 *
 * @api
 */
final readonly class PdoConnectionAdapter implements ConnectionAdapterInterface
{
    private SqlDialectInterface $dialect;

    private TransactionGuard $guard;

    /**
     * @param null|SqlDialectInterface $dialect an explicit dialect always wins; without one the dialect
     *                                          follows PDO::ATTR_DRIVER_NAME: `mysql` (MySQL and MariaDB)
     *                                          gets {@see MysqlSqlDialect}, `pgsql` gets
     *                                          {@see PostgresSqlDialect}, anything else (SQLite included)
     *                                          gets {@see StandardSqlDialect}
     */
    public function __construct(
        private PDO $pdo,
        ?SqlDialectInterface $dialect = null,
    ) {
        $this->guard = new TransactionGuard($pdo);
        $this->dialect = $dialect ?? $this->dialectForDriver($pdo);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    public function supports(Capability $feature): bool
    {
        return match ($feature) {
            Capability::Transactions, Capability::Streaming => true,
            Capability::RowLock => in_array($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['mysql', 'pgsql'], true),
            Capability::UpdateLimit => $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql',
            default => false,
        };
    }

    public function dialect(): SqlDialectInterface
    {
        return $this->dialect;
    }

    public function execute(string $sql, array $params = []): int
    {
        try {
            // SQLite's rowCount() is sqlite3_changes(), which a DDL statement
            // does not reset: CREATE or DROP after a DML would report the DML's
            // count. total_changes() moves only on INSERT, UPDATE and DELETE,
            // so an unchanged total means the statement changed no row.
            $sqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $before = $sqlite ? $this->totalChanges() : 0;

            $stmt = $this->prepare($sql);
            $this->bindAndExecute($stmt, $params);
            $this->guard->after();

            if ($sqlite && $this->totalChanges() === $before) {
                return 0;
            }

            return $stmt->rowCount();
        } catch (PDOException $pdoException) {
            throw $this->failure('SQL execute failed', $pdoException);
        }
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        try {
            $stmt = $this->prepare($sql);
            $this->bindAndExecute($stmt, $params);
            $row = $stmt->fetch();

            return $row !== false ? $row : null;
        } catch (PDOException $pdoException) {
            throw $this->failure('SQL fetch failed', $pdoException);
        }
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        try {
            $stmt = $this->prepare($sql);
            $this->bindAndExecute($stmt, $params);

            return $stmt->fetchAll();
        } catch (PDOException $pdoException) {
            throw $this->failure('SQL fetchAll failed', $pdoException);
        }
    }

    public function transaction(callable $work): mixed
    {
        if ($this->guard->isOpen()) {
            return $this->nested($work);
        }

        try {
            $this->pdo->beginTransaction();
        } catch (PDOException $pdoException) {
            throw $this->failure('SQL begin failed', $pdoException);
        }

        $this->guard->open();

        try {
            $result = $work($this);
            $this->guard->assertCanCommit();
            $this->commit();

            return $result;
        } catch (Throwable $throwable) {
            try {
                // The server may have ended it already.
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } catch (PDOException) {
                // The caller needs the first failure, not the one of the rollback.
            }

            throw $this->guard->reasonOf($throwable);
        } finally {
            $this->guard->close();
        }
    }

    public function insert(string $table, array $record): int
    {
        if ($record === []) {
            throw new MiddagPersistenceException('SQL insert failed: empty record.');
        }

        $table = SqlIdentifier::table($table);
        $columns = $this->columnNames($record);
        $placeholders = array_map(static fn (string $column): string => ':' . $column, $columns);

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->quotePath($table),
            implode(', ', array_map($this->quoteIdentifier(...), $columns)),
            implode(', ', $placeholders),
        );

        try {
            $stmt = $this->prepare($sql);
            $this->bindAndExecute($stmt, $record);

            return $this->lastInsertId($this->quotePath($table), $record);
        } catch (PDOException $pdoException) {
            throw $this->failure('SQL insert failed', $pdoException);
        }
    }

    public function update(string $table, array $record): void
    {
        if (!isset($record['id'])) {
            throw new MiddagPersistenceException('SQL update failed: record has no id.');
        }

        $id = $record['id'];
        unset($record['id']);

        if ($record === []) {
            return;
        }

        $table = SqlIdentifier::table($table);
        $assignments = array_map(fn (string $column): string => sprintf('%s = :%s', $this->quoteIdentifier($column), $column), $this->columnNames($record));

        $sql = sprintf('UPDATE %s SET %s WHERE %s = :id', $this->quotePath($table), implode(', ', $assignments), $this->quoteIdentifier('id'));

        $params = $record;
        $params['id'] = $id;

        try {
            $stmt = $this->prepare($sql);
            $this->bindAndExecute($stmt, $params);
        } catch (PDOException $pdoException) {
            throw $this->failure('SQL update failed', $pdoException);
        }
    }

    public function delete(string $table, array $conditions): void
    {
        if ($conditions === []) {
            // Empty conditions would compile to `DELETE FROM <table>` and wipe
            // every row. Refuse it (consistent with the insert/update guards);
            // an intentional one is deleteAll() of the query builder.
            throw new MiddagPersistenceException('SQL delete failed: refusing to delete all rows (empty conditions).');
        }

        $table = SqlIdentifier::table($table);
        [$where, $params] = $this->buildWhere($conditions);

        $sql = sprintf('DELETE FROM %s%s', $this->quotePath($table), $where);

        try {
            $stmt = $this->prepare($sql);
            $this->bindAndExecute($stmt, $params);
        } catch (PDOException $pdoException) {
            throw $this->failure('SQL delete failed', $pdoException);
        }
    }

    public function find(string $table, array $conditions): ?array
    {
        $table = SqlIdentifier::table($table);
        [$where, $params] = $this->buildWhere($conditions);

        return $this->fetch(sprintf('SELECT * FROM %s%s', $this->quotePath($table), $where), $params);
    }

    public function findAll(string $table, array $conditions = []): array
    {
        $table = SqlIdentifier::table($table);
        [$where, $params] = $this->buildWhere($conditions);

        return $this->fetchAll(sprintf('SELECT * FROM %s%s', $this->quotePath($table), $where), $params);
    }

    public function cursor(string $sql, array $params = []): iterable
    {
        try {
            $stmt = $this->prepare($sql);
            $this->bindAndExecute($stmt, $params);
        } catch (PDOException $pdoException) {
            throw $this->failure('SQL cursor failed', $pdoException);
        }

        return (function () use ($stmt): Generator {
            while (true) {
                try {
                    $row = $stmt->fetch();
                } catch (PDOException $pdoException) {
                    throw $this->failure('SQL cursor failed', $pdoException);
                }

                if ($row === false) {
                    return;
                }

                yield $row;
            }
        })();
    }

    /**
     * A part of the open transaction: it commits with it, and its failure ends
     * it, also when the work of the outer one catches the exception.
     */
    private function nested(callable $work): mixed
    {
        $this->guard->refuseAfterAFailure();

        try {
            $result = $work($this);
            $this->guard->assertCanCommit();

            return $result;
        } catch (Throwable $throwable) {
            $failure = $this->guard->reasonOf($throwable);
            $this->guard->fail($failure);

            throw $failure;
        }
    }

    private function commit(): void
    {
        try {
            $this->pdo->commit();
        } catch (PDOException $pdoException) {
            throw $this->failure($this->guard->commitFailure($pdoException), $pdoException);
        }
    }

    /**
     * @throws MiddagPersistenceException when the open transaction does not accept the statement
     */
    private function prepare(string $sql): PDOStatement
    {
        $this->guard->before($sql);

        return $this->pdo->prepare($sql);
    }

    private function failure(string $what, PDOException $pdoException): MiddagPersistenceException
    {
        $cause = DriverFailure::withoutValues($pdoException);
        $failure = $this->repeatsAKey($pdoException)
            ? new MiddagDuplicateRecordException($what . ': a record with this key is already there.', 0, $cause)
            : new MiddagPersistenceException($what . '.', 0, $cause);
        $this->guard->fail($failure);

        return $failure;
    }

    /**
     * Whether the statement repeated a primary or a unique key. PostgreSQL has
     * a SQLSTATE for it. MySQL and SQLite put every broken constraint under
     * 23000: the first has a number for it, and the second only its message.
     */
    private function repeatsAKey(PDOException $pdoException): bool
    {
        $state = (string) ($pdoException->errorInfo[0] ?? $pdoException->getCode());

        if ('23505' === $state) {
            return true;
        }

        return '23000' === $state && match ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'mysql' => in_array((int) ($pdoException->errorInfo[1] ?? 0), [1062, 1586], true),
            'sqlite' => 1 === preg_match('/UNIQUE constraint failed|PRIMARY KEY must be unique|(?:is|are) not unique/', $pdoException->getMessage()),
            default => false,
        };
    }

    private function dialectForDriver(PDO $pdo): SqlDialectInterface
    {
        return match ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'mysql' => new MysqlSqlDialect(),
            'pgsql' => new PostgresSqlDialect(),
            'sqlite' => new StandardSqlDialect(rowLocks: false),
            default => new StandardSqlDialect(),
        };
    }

    /**
     * The id generated by the INSERT just run, or 0 when the table has none.
     *
     * PostgreSQL's lastInsertId() reads lastval(), which raises (and aborts an
     * open transaction) when the session never used a sequence, so the table's
     * own serial sequence is looked up first. When the record wrote that
     * column itself, the sequence was not advanced (currval() would raise),
     * so the written value is the key.
     *
     * @param array<string, mixed> $record
     */
    private function lastInsertId(string $table, array $record = []): int
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return (int) $this->pdo->lastInsertId();
        }

        // The sequence behind the table's generated key (serial or identity),
        // whatever the column is called; the primary-key column wins when
        // several columns own a sequence. No row when the table has none.
        $stmt = $this->pdo->prepare(
            'SELECT pg_get_serial_sequence(CAST(:table AS text), a.attname) AS sequence, a.attname AS name FROM pg_attribute a'
            . ' LEFT JOIN pg_index i ON i.indrelid = a.attrelid AND i.indisprimary AND a.attnum = ANY (i.indkey)'
            . ' WHERE a.attrelid = CAST(CAST(:table AS text) AS regclass) AND a.attnum > 0 AND NOT a.attisdropped'
            . ' AND pg_get_serial_sequence(CAST(:table AS text), a.attname) IS NOT NULL'
            . ' ORDER BY (i.indrelid IS NOT NULL) DESC, a.attnum LIMIT 1',
        );
        $this->bindAndExecute($stmt, ['table' => $table]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row) || !is_string($row['sequence'] ?? null)) {
            return 0;
        }

        $name = $row['name'] ?? null;

        if (is_string($name) && isset($record[$name]) && is_numeric($record[$name])) {
            return (int) $record[$name];
        }

        return (int) $this->pdo->lastInsertId($row['sequence']);
    }

    /**
     * Build a parameterized WHERE clause from equality conditions.
     *
     * @param array<string, mixed> $conditions
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildWhere(array $conditions): array
    {
        if ($conditions === []) {
            return ['', []];
        }

        $clauses = array_map(fn (string $column): string => sprintf('%s = :%s', $this->quoteIdentifier($column), $column), $this->columnNames($conditions));

        return [' WHERE ' . implode(' AND ', $clauses), $conditions];
    }

    private function quoteIdentifier(string $segment): string
    {
        return $this->dialect->quoteIdentifier($segment);
    }

    /**
     * The physical name the dialect gives a validated logical table name
     * (its prefix, for one), with each dotted segment quoted.
     */
    private function quotePath(string $table): string
    {
        return implode('.', array_map($this->quoteIdentifier(...), explode('.', $this->dialect->table($table))));
    }

    /**
     * Validate the keys of a record or condition map as bare column names;
     * each key is also the name of its placeholder.
     *
     * @param array<array-key, mixed> $record
     *
     * @return list<string>
     */
    private function columnNames(array $record): array
    {
        return array_map(
            static fn (int|string $column): string => SqlIdentifier::name((string) $column),
            array_keys($record),
        );
    }

    /**
     * Bind params to a prepared statement type-aware, then execute.
     *
     * Passing the array straight to PDOStatement::execute() binds every value
     * as PARAM_STR; numeric comparisons against expressions without column
     * affinity (e.g. `HAVING COUNT(*) > ?`) then fail on SQLite/PostgreSQL,
     * which order numerics before text. Detect int/bool/null and bind with the
     * matching PDO type. Positional params (int keys) bind 1-based; named
     * params (string keys) bind as `:name`.
     *
     * @param array<int|string, mixed> $params
     */
    private function bindAndExecute(PDOStatement $stmt, array $params): void
    {
        foreach ($params as $key => $value) {
            $parameter = is_int($key) ? $key + 1 : ':' . $key;
            $stmt->bindValue($parameter, $value, $this->paramType($value));
        }

        $stmt->execute();
    }

    private function paramType(mixed $value): int
    {
        return match (true) {
            is_int($value) => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_BOOL,
            $value === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };
    }

    private function totalChanges(): int
    {
        $total = $this->pdo->query('SELECT total_changes()');

        return $total === false ? 0 : (int) $total->fetchColumn();
    }
}
