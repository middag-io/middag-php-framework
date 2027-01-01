<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Contract;

use Middag\Framework\Exception\MiddagPersistenceException;

/**
 * Contract for platform-specific DDL generators.
 *
 * Each platform adapter (Moodle xmldb, WordPress dbDelta, raw SQL) implements
 * this interface to translate platform-agnostic schema descriptors into
 * executable DDL operations.
 *
 * @api
 */
interface SchemaBuilderAdapterInterface
{
    /**
     * Create a table from a schema descriptor.
     *
     * Called during install or when a table is missing.
     *
     * @param array<string, mixed> $descriptor schema descriptor from SchemaBuilder::table()
     */
    public function createTable(array $descriptor): void;

    /**
     * Drop an existing table.
     *
     * @param string $tableName physical table name (without platform prefix if applicable)
     */
    public function dropTable(string $tableName): void;

    /**
     * Add a column to an existing table.
     *
     * @param string               $tableName physical table name
     * @param array<string, mixed> $column    column descriptor (same format as in the schema descriptor)
     */
    public function addColumn(string $tableName, array $column): void;

    /**
     * Drop a column from an existing table.
     *
     * @param string $tableName  physical table name
     * @param string $columnName column to drop
     */
    public function dropColumn(string $tableName, string $columnName): void;

    /**
     * Add an index to an existing table.
     *
     * @param string               $tableName physical table name
     * @param array<string, mixed> $index     index descriptor (same format as in the schema descriptor)
     */
    public function addIndex(string $tableName, array $index): void;

    /**
     * Drop an index from an existing table.
     *
     * The name and the columns are always needed, and are of the same index:
     *
     * - An adapter that finds the index by its name compares the columns, their names
     *   and their order, and refuses before it drops anything when they are others.
     * - An adapter of a host that gives its own names, such as Moodle, cannot check the
     *   name. It finds the index by the columns, and ignores the name.
     *
     * An index that does not exist is not an error: a migration that stopped in the
     * middle runs again. A failure of the database is one.
     *
     * Where the library puts the name of the table before the one of the index, an index
     * over these columns that has the bare name is refused, and not passed over. An index
     * of any other name is not told, also over the same columns.
     *
     * @param string       $tableName physical table name
     * @param string       $indexName index name to drop, as the descriptor says it
     * @param list<string> $fields    the columns that the index covers, in their order
     *
     * @throws MiddagPersistenceException when $fields is empty, or when the index with that name covers other columns, or does not have the name of the table before it
     */
    public function dropIndex(string $tableName, string $indexName, array $fields): void;

    /**
     * Check whether a table exists in the platform's database.
     *
     * @param string $tableName physical table name
     */
    public function tableExists(string $tableName): bool;

    /**
     * Check whether a column exists in a table.
     *
     * @param string $tableName  physical table name
     * @param string $columnName column name to check
     */
    public function columnExists(string $tableName, string $columnName): bool;

    /**
     * Check whether $tableName has an index (of any name, unique or not)
     * covering exactly $columns, in that order.
     *
     * MigrationRunner::upgrade() relies on this to converge the descriptor
     * indexes of tables that already exist. Returns false when the table is
     * absent.
     *
     * @param string       $tableName physical table name
     * @param list<string> $columns   ordered column names
     */
    public function indexExistsOnColumns(string $tableName, array $columns): bool;
}
