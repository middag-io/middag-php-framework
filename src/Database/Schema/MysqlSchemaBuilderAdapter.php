<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Schema;

use Middag\Framework\Database\Contract\ConnectionInterface;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\MysqlSqlDialect;
use Throwable;

/**
 * MySQL/MariaDB DDL adapter for zero-dependency standalone deployments.
 *
 * Translates MIDDAG schema descriptors to MySQL-flavoured SQL (AUTO_INCREMENT,
 * TINYINT, DOUBLE) and executes them via a ConnectionInterface. For PostgreSQL
 * or engine-agnostic DDL, bind {@see DbalSchemaBuilderAdapter} instead (opt-in
 * doctrine/dbal), which emits the correct per-engine syntax.
 *
 * Platform adapters (Moodle xmldb, WordPress dbDelta) provide their own
 * SchemaBuilderAdapterInterface implementations.
 *
 * @api
 */
final readonly class MysqlSchemaBuilderAdapter implements SchemaBuilderAdapterInterface
{
    private SqlDialectInterface $dialect;

    public function __construct(private ConnectionInterface $connection)
    {
        // MySQL and MariaDB quote identifiers with backticks.
        $this->dialect = new MysqlSqlDialect();
    }

    public function createTable(array $descriptor): void
    {
        DescriptorFields::check($descriptor);

        $table = $descriptor['name'];
        $cols = [];
        $sequenceKey = null;

        foreach ($descriptor['columns'] ?? [] as $col) {
            $line = $this->columnDdl($col);
            $cols[] = $line;

            if (!empty($col['sequence'])) {
                $sequenceKey = (string) $col['name'];
            }
        }

        // A sequence column owns the PRIMARY KEY (AUTO_INCREMENT must be keyed);
        // otherwise honour a composite PK declared in descriptor['keys'].
        $primaryKey = $sequenceKey !== null ? [$sequenceKey] : DescriptorFields::ofPrimaryKey($descriptor);

        if ($primaryKey !== []) {
            $cols[] = sprintf('PRIMARY KEY (%s)', $this->quoteList($primaryKey));
        }

        foreach ($descriptor['indexes'] ?? [] as $idx) {
            $unique = empty($idx['unique']) ? '' : 'UNIQUE ';
            $fields = $this->quoteList(DescriptorFields::ofIndex($idx, (string) $table));
            $idxName = $this->indexName((string) $table, $idx);
            $cols[] = sprintf('%sINDEX %s (%s)', $unique, $this->quote($idxName), $fields);
        }

        $colsSql = implode(",\n  ", $cols);
        $this->connection->execute(sprintf("CREATE TABLE IF NOT EXISTS %s (\n  %s\n)", $this->quote((string) $table), $colsSql));
    }

    public function dropTable(string $tableName): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS ' . $this->quote($tableName));
    }

    public function addColumn(string $tableName, array $column): void
    {
        $ddl = $this->columnDdl($column);
        $this->connection->execute(sprintf('ALTER TABLE %s ADD COLUMN %s', $this->quote($tableName), $ddl));
    }

    public function dropColumn(string $tableName, string $columnName): void
    {
        $this->connection->execute(sprintf('ALTER TABLE %s DROP COLUMN %s', $this->quote($tableName), $this->quote($columnName)));
    }

    public function addIndex(string $tableName, array $index): void
    {
        $unique = empty($index['unique']) ? '' : 'UNIQUE ';
        $fields = $this->quoteList(DescriptorFields::ofIndex($index, $tableName));
        $name = $this->indexName($tableName, $index);
        $this->connection->execute(sprintf('CREATE %sINDEX %s ON %s (%s)', $unique, $this->quote($name), $this->quote($tableName), $fields));
    }

    public function dropIndex(string $tableName, string $indexName, array $fields): void
    {
        DescriptorFields::ofIndex(['name' => $indexName, 'fields' => $fields], $tableName);

        // MySQL has no `IF EXISTS` on DROP INDEX, so the index is looked for first:
        // to ignore the error of the statement would hide a real failure too.
        // The name is fitted to 64 bytes exactly as on create, so a long name
        // resolves to the index createTable()/addIndex() emitted.
        $name = IndexName::fit($indexName, IndexName::MYSQL_MAX_BYTES);

        $rows = $this->connection->fetchAll(
            'SELECT column_name AS column_name FROM information_schema.statistics '
            . 'WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? ORDER BY seq_in_index',
            [$tableName, $name],
        );

        if ($rows !== []) {
            DescriptorFields::refuseAnotherIndex($tableName, $indexName, $fields, array_column($rows, 'column_name'));
            $this->connection->execute(sprintf('DROP INDEX %s ON %s', $this->quote($name), $this->quote($tableName)));
        }
    }

    /**
     * Reports whether $tableName exists.
     *
     * Probes information_schema.tables; engines that lack that catalogue
     * (SQLite and SQLite-like) throw, so on any Throwable it falls back to
     * `SELECT 1 FROM <table> WHERE 1=0` — a no-row probe that succeeds when
     * the table is present and throws again (→ false) when it is not.
     *
     * @param string $tableName unqualified table name to look up
     */
    public function tableExists(string $tableName): bool
    {
        try {
            $row = $this->connection->fetch(
                'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
                [$tableName]
            );

            return $row !== null;
        } catch (Throwable) {
            // Fallback for SQLite
            try {
                $this->connection->execute(sprintf('SELECT 1 FROM %s WHERE 1=0', $this->quote($tableName)));

                return true;
            } catch (Throwable) {
                return false;
            }
        }
    }

    public function columnExists(string $tableName, string $columnName): bool
    {
        try {
            $row = $this->connection->fetch(
                'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1',
                [$tableName, $columnName]
            );

            return $row !== null;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Reports whether $tableName has an index over exactly $columns, in order.
     *
     * Reads information_schema.statistics scoped to the current schema. A probe
     * failure is propagated rather than read as "absent": a wrong "absent"
     * would make the caller issue a duplicate CREATE INDEX.
     */
    public function indexExistsOnColumns(string $tableName, array $columns): bool
    {
        $rows = $this->connection->fetchAll(
            'SELECT index_name AS index_name, column_name AS column_name FROM information_schema.statistics '
            . 'WHERE table_schema = DATABASE() AND table_name = ? ORDER BY index_name, seq_in_index',
            [$tableName]
        );

        $byIndex = [];
        foreach ($rows as $row) {
            $byIndex[$row['index_name']][] = $row['column_name'];
        }

        return in_array($columns, $byIndex, true);
    }

    private function quote(string $name): string
    {
        return $this->dialect->quoteIdentifier($name);
    }

    /**
     * @param list<string> $names
     */
    private function quoteList(array $names): string
    {
        return implode(', ', array_map($this->quote(...), $names));
    }

    /**
     * The index name: the descriptor's, fitted to the engine limit, or
     * the name DBAL generates ({@see IndexName::generated()}) when it has none.
     *
     * @param array<string, mixed> $index
     */
    private function indexName(string $tableName, array $index): string
    {
        $explicit = (string) ($index['name'] ?? '');
        if ($explicit === '') {
            // The name DBAL generates, so one descriptor gets one name on
            // every adapter.
            return IndexName::generated(
                $tableName,
                DescriptorFields::ofIndex($index, $tableName),
                !empty($index['unique']),
                IndexName::POSTGRESQL_MAX_BYTES,
            );
        }

        return IndexName::fit($explicit, IndexName::MYSQL_MAX_BYTES);
    }

    /**
     * A string DEFAULT as a hex literal: it holds the exact bytes whatever the
     * session's sql_mode is. Backslash escaping (addslashes) changes the value
     * under NO_BACKSLASH_ESCAPES, and a quote function would need the live
     * connection, which this adapter's contract does not have.
     *
     * Only a string column (VARCHAR, TEXT) takes the hex form, introduced as
     * utf8mb4 so the engine converts it to the column's charset instead of
     * storing the raw bytes; a hex literal on a date, decimal or other column
     * would be read as bytes or a number, so those keep the quoted literal.
     * The kind of default follows the column type, never the value's look: a
     * '007' in a VARCHAR is text.
     */
    private function quoteLiteral(string $value, string $mappedType): string
    {
        if (!$this->isStringType($mappedType)) {
            return "'" . addslashes($value) . "'";
        }

        return $value === '' ? "''" : '_utf8mb4 0x' . bin2hex($value);
    }

    private function isStringType(string $mappedType): bool
    {
        return str_starts_with($mappedType, 'VARCHAR') || $mappedType === 'TEXT';
    }

    private function isNumericType(string $mappedType): bool
    {
        foreach (['INT', 'BIGINT', 'SMALLINT', 'TINYINT', 'DOUBLE', 'DECIMAL'] as $prefix) {
            if (str_starts_with($mappedType, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $col */
    private function columnDdl(array $col): string
    {
        $name = $this->quote((string) $col['name']);
        $type = $this->mapType($col);
        // A sequence (AUTO_INCREMENT) column is always NOT NULL: MySQL rejects
        // an explicit NULL on it (error 1171).
        $null = empty($col['notnull']) && empty($col['sequence']) ? 'NULL' : 'NOT NULL';
        $auto = empty($col['sequence']) ? '' : 'AUTO_INCREMENT';
        $default = '';

        if (isset($col['default']) && empty($col['sequence'])) {
            $default = 'DEFAULT ' . ($this->isNumericType($type) && is_numeric($col['default'])
                ? $col['default']
                : $this->quoteLiteral((string) $col['default'], $type));
        }

        return trim(sprintf('%s %s %s %s %s', $name, $type, $null, $auto, $default));
    }

    /** @param array<string, mixed> $col */
    private function mapType(array $col): string
    {
        $type = strtolower((string) ($col['type'] ?? 'text'));
        $len = $col['length'] ?? null;

        return match ($type) {
            'int', 'integer' => $len !== null ? sprintf('INT(%s)', $len) : 'INT',
            'bigint' => 'BIGINT',
            'smallint' => 'SMALLINT',
            'char', 'varchar' => 'VARCHAR(' . ($len ?? 255) . ')',
            'text', 'longtext' => 'TEXT',
            'float', 'number' => 'DOUBLE',
            'decimal', 'numeric' => 'DECIMAL(' . ($col['length'] ?? 10) . ',' . ($col['decimals'] ?? 2) . ')',
            'datetime' => 'DATETIME',
            'date' => 'DATE',
            'boolean', 'bool' => 'TINYINT(1)',
            'blob', 'binary' => 'BLOB',
            default => 'TEXT',
        };
    }
}
