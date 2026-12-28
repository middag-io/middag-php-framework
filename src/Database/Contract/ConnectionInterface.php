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
     * It never returns as if it had saved when it did not: a statement that
     * failed inside, and whose exception the callable caught, either leaves the
     * rest of the work saved or makes this method throw with nothing saved.
     * Which of the two is up to the adapter, so portable code does not catch
     * the failure of a statement to go on in the same transaction. With
     * `PdoConnectionAdapter` the first failure ends the transaction: no other
     * statement runs, and that failure is thrown at the end. A statement that
     * MySQL commits by itself, such as `CREATE TABLE`, is refused inside.
     *
     * Nesting is not part of the contract: an adapter may refuse a nested call
     * or join the outer transaction, and a caller that needs a nested scope must
     * check the adapter. `PdoConnectionAdapter` does not nest: PDO refuses a
     * second `beginTransaction()` while one is active and raises its own
     * `PDOException`, which is not wrapped.
     */
    public function transaction(callable $work): mixed;
}
