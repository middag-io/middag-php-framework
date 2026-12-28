<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Contract;

use Middag\Framework\Exception\MiddagPersistenceException;

/**
 * Minimal platform-agnostic database connection contract.
 *
 * Standalone apps and adapters implement this; platform-specific
 * connections (e.g. WordPress $wpdb, Moodle $DB) wrap their own APIs.
 *
 * Contract semantics shared by every method:
 *
 * - Parameters: `$params` is either a positional list (`?` placeholders, bound
 *   in order) or a name => value map (`:name` placeholders). Named parameters
 *   are order-independent: the order of the map does not matter.
 * - Failures: a failed statement raises `MiddagPersistenceException` with the
 *   original host or driver exception kept as `previous` (as
 *   `PdoConnectionAdapter` does). A write that repeats a primary or a unique
 *   key raises its subclass `MiddagDuplicateRecordException`, whose message
 *   carries no text of the database. An adapter that cannot wrap a host failure
 *   yet says so in its own documentation.
 *
 * @api
 */
interface ConnectionInterface
{
    /**
     * Execute a write statement (INSERT, UPDATE, DELETE, DDL).
     *
     * @param array<int|string, mixed> $params
     *
     * @return int the number of rows affected as reported by the driver; 0
     *             means no row matched or changed; DDL returns 0; MySQL-family
     *             drivers report changed rows, not matched rows, as Doctrine does,
     *             unless the connection enables found rows (CLIENT_FOUND_ROWS / PDO::MYSQL_ATTR_FOUND_ROWS)
     *
     * @throws MiddagPersistenceException when the statement fails
     */
    public function execute(string $sql, array $params = []): int;

    /**
     * Fetch a single row, or null when no rows match.
     *
     * @param array<int|string, mixed> $params
     *
     * @return null|array<string, mixed>
     *
     * @throws MiddagPersistenceException when the statement fails
     */
    public function fetch(string $sql, array $params = []): ?array;

    /**
     * Fetch all matching rows.
     *
     * @param array<int|string, mixed> $params
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws MiddagPersistenceException when the statement fails
     */
    public function fetchAll(string $sql, array $params = []): array;

    /**
     * Execute a callable inside a transaction.
     *
     * If the callable throws, the transaction is rolled back and the exception
     * is rethrown unchanged. The callable receives the connection and its return
     * value is returned.
     *
     * The first failure ends the whole transaction, also when the callable
     * caught the exception: nothing is saved, and this method throws that
     * failure at the end. A failure is a statement that the database refused, or
     * a nested call that threw. A repeated key that the statement accepts by
     * itself, such as one with {@see SqlDialectInterface::upsertClause()}, is not
     * one, and the rest goes on. Portable code catches the exception outside
     * this method. In `PdoConnectionAdapter` no other statement runs after the
     * failure, and a statement that MySQL commits by itself, such as `CREATE
     * TABLE`, is refused inside.
     *
     * Nesting is not part of the contract: an adapter may refuse a nested call
     * or join the outer transaction. One that joins never undoes the nested part
     * alone. `PdoConnectionAdapter` does not nest: PDO refuses a second
     * `beginTransaction()` while one is active and raises its own
     * `PDOException`, which is not wrapped, and the outer transaction goes on.
     */
    public function transaction(callable $work): mixed;
}
