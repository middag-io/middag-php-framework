<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Schema;

use Middag\Framework\Database\Contract\ConnectionInterface;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\StandardSqlDialect;
use Middag\Framework\Exception\MiddagPersistenceException;
use Throwable;

/**
 * SQLite DDL adapter for standalone deployments using ext-pdo_sqlite.
 *
 * Differs from {@see MysqlSchemaBuilderAdapter}
 * (which targets MySQL syntax) by emitting SQLite-native column types and using
 * `INTEGER PRIMARY KEY AUTOINCREMENT` instead of `AUTO_INCREMENT`.
 *
 * @api
 */
final readonly class SqliteSchemaBuilderAdapter implements SchemaBuilderAdapterInterface
{
    private SqlDialectInterface $dialect;

    public function __construct(private ConnectionInterface $connection)
    {
        // SQLite quotes identifiers with double quotes, like the standard dialect.
        $this->dialect = new StandardSqlDialect();
    }

    public function createTable(array $descriptor): void
    {
        $table = $descriptor['name'];
        $cols = [];
        $hasSequence = false;

        foreach ($descriptor['columns'] ?? [] as $col) {
            if (!empty($col['sequence'])) {
                $cols[] = sprintf('%s INTEGER PRIMARY KEY AUTOINCREMENT', $this->quote((string) $col['name']));
                $hasSequence = true;

                continue;
            }

            $cols[] = $this->columnDdl($col);
        }

        // A sequence column carries an inline PRIMARY KEY; otherwise honour a
        // composite PK declared in descriptor['keys'] as a table constraint.
        if (!$hasSequence) {
            $primaryKey = $this->primaryKeyColumns($descriptor);

            if ($primaryKey !== []) {
                $cols[] = sprintf('PRIMARY KEY (%s)', $this->quoteList($primaryKey));
            }
        }

        $sql = sprintf('CREATE TABLE IF NOT EXISTS %s (%s)', $this->quote($table), implode(', ', $cols));
        $this->connection->execute($sql);

        // SQLite has no inline INDEX clause: emit declared indexes after the
        // table (idempotent via CREATE INDEX IF NOT EXISTS in addIndex()).
        foreach ($descriptor['indexes'] ?? [] as $index) {
            $this->addIndex($table, $index);
        }
    }

    public function dropTable(string $tableName): void
    {
        $this->connection->execute(sprintf('DROP TABLE IF EXISTS %s', $this->quote($tableName)));
    }

    public function addColumn(string $tableName, array $column): void
    {
        $this->connection->execute(sprintf('ALTER TABLE %s ADD COLUMN %s', $this->quote($tableName), $this->columnDdl($column)));
    }

    public function dropColumn(string $tableName, string $columnName): void
    {
        $this->connection->execute(sprintf('ALTER TABLE %s DROP COLUMN %s', $this->quote($tableName), $this->quote($columnName)));
    }

    public function addIndex(string $tableName, array $index): void
    {
        $unique = empty($index['unique']) ? '' : 'UNIQUE';
        $fields = $this->indexFields($index);
        $cols = $this->quoteList($fields);
        // Qualify the descriptor's (table-local) index name with the table.
        // MIDDAG descriptors name indexes per table (idiomatic for MySQL/Moodle,
        // whose index namespace is per-table), but SQLite namespaces indexes per
        // schema, so a bare name reused across tables (e.g. `status`, `userid`)
        // collides — and `CREATE INDEX IF NOT EXISTS` silently no-ops the
        // duplicate, dropping the second table's index. An unnamed index gets the
        // name IndexName::generated() computes, the one DBAL gives it. Mirrors DbalSchemaBuilderAdapter,
        // including the 63-byte fit: SQLite has no length limit, but the same
        // descriptor then gets the same index name here and through DBAL.
        $explicit = (string) ($index['name'] ?? '');
        $name = $explicit !== ''
            ? IndexName::qualified($tableName, $explicit, IndexName::POSTGRESQL_MAX_BYTES)
            : IndexName::generated($tableName, $fields, $unique !== '', IndexName::POSTGRESQL_MAX_BYTES);

        // An index stored under the full name before names were fitted is the
        // same index: IF NOT EXISTS only checks the fitted name, so skip it
        // here rather than create a duplicate.
        if ($explicit !== '' && $this->hasLegacyFullName($tableName, $explicit, $name)) {
            return;
        }

        $this->connection->execute(sprintf('CREATE %s INDEX IF NOT EXISTS %s ON %s (%s)', $unique, $this->quote($name), $this->quote($tableName), $cols));
    }

    public function dropIndex(string $tableName, string $indexName, array $fields = []): void
    {
        // Identifier-based adapter: SQLite drops by name; $fields is only
        // consumed by field-set adapters (Moodle xmldb). addIndex() stores the
        // fitted table-qualified name, so resolve the short name against this
        // table first, then the names stored before names were fitted or
        // qualified. SQLite index names are schema-wide: only an index that
        // belongs to $tableName is dropped.
        foreach (IndexName::dropCandidates($tableName, $indexName, IndexName::POSTGRESQL_MAX_BYTES) as $candidate) {
            if ($this->indexBelongsTo($tableName, $candidate)) {
                $this->connection->execute(sprintf('DROP INDEX IF EXISTS %s', $this->quote($candidate)));

                return;
            }
        }
    }

    public function tableExists(string $tableName): bool
    {
        try {
            $row = $this->connection->fetch(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?",
                [$tableName],
            );

            return $row !== null;
        } catch (Throwable) {
            return false;
        }
    }

    public function indexExistsOnColumns(string $tableName, array $columns): bool
    {
        try {
            foreach ($this->connection->fetchAll(sprintf('PRAGMA index_list(%s)', $this->quote($tableName))) as $index) {
                $info = $this->connection->fetchAll(sprintf('PRAGMA index_info(%s)', $this->quote((string) $index['name'])));
                usort($info, static fn (array $a, array $b): int => $a['seqno'] <=> $b['seqno']);

                if (array_column($info, 'name') === $columns) {
                    return true;
                }
            }

            return false;
        } catch (Throwable) {
            return false;
        }
    }

    public function columnExists(string $tableName, string $columnName): bool
    {
        try {
            $rows = $this->connection->fetchAll(sprintf('PRAGMA table_info(%s)', $this->quote($tableName)));
            foreach ($rows as $row) {
                if (($row['name'] ?? null) === $columnName) {
                    return true;
                }
            }

            return false;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * True when $tableName already has the index under its full qualified name
     * and that name differs from the fitted one $fittedName.
     */
    private function hasLegacyFullName(string $tableName, string $indexName, string $fittedName): bool
    {
        $fullName = $tableName . '_' . $indexName;

        if ($fullName === $fittedName) {
            return false;
        }

        return $this->indexBelongsTo($tableName, $fullName);
    }

    private function indexBelongsTo(string $tableName, string $indexName): bool
    {
        return $this->connection->fetch(
            "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ?",
            [$tableName, $indexName],
        ) !== null;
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

    /** @param array<string, mixed> $col */
    private function columnDdl(array $col): string
    {
        $name = $this->quote((string) $col['name']);
        $type = $this->mapType($col);
        $null = empty($col['notnull']) ? 'NULL' : 'NOT NULL';
        $default = '';

        if (array_key_exists('default', $col)) {
            $default = 'DEFAULT ' . (is_numeric($col['default'])
                ? (string) $col['default']
                : "'" . str_replace("'", "''", (string) $col['default']) . "'");
        }

        return trim(sprintf('%s %s %s %s', $name, $type, $null, $default));
    }

    /** @param array<string, mixed> $col */
    private function mapType(array $col): string
    {
        $type = strtolower((string) ($col['type'] ?? 'text'));

        return match ($type) {
            'int', 'integer', 'bigint', 'smallint' => 'INTEGER',
            'char', 'varchar' => 'TEXT', // SQLite has no fixed-length string types
            'text', 'longtext' => 'TEXT',
            // No type of SQLite is exact and also sorts and compares numbers: a
            // decimal keeps about 15 digits here (see the Column attribute).
            'float', 'number', 'decimal', 'numeric' => 'REAL',
            'datetime', 'date' => 'TEXT',
            'boolean', 'bool' => 'INTEGER',
            'blob', 'binary' => 'BLOB',
            default => 'TEXT',
        };
    }

    /**
     * Resolve index column names, tolerating both descriptor keys in use
     * ('fields' and 'columns'). An index with no resolvable columns is a
     * malformed descriptor: throw rather than emit a corrupt empty `()`.
     *
     * @param array<string, mixed> $index
     *
     * @return list<string>
     *
     * @throws MiddagPersistenceException when neither key yields columns
     */
    private function indexFields(array $index): array
    {
        $fields = $index['fields'] ?? $index['columns'] ?? [];
        $fields = is_array($fields) ? array_values(array_map('strval', $fields)) : [];

        if ($fields === []) {
            throw new MiddagPersistenceException(sprintf(
                'Index "%s" must declare at least one column (descriptor key "fields" or "columns").',
                $index['name'] ?? '(unnamed)',
            ));
        }

        return $fields;
    }

    /**
     * Composite PRIMARY KEY columns from descriptor['keys'] (entries explicitly
     * typed 'primary'). Returns [] when none — the caller then relies on the
     * sequence column's inline PRIMARY KEY instead.
     *
     * Only an explicit `type => 'primary'` is treated as the primary key. Other
     * entries — foreign keys, or keys with no `type` — are skipped, so a foreign
     * key declared without a type is never mis-emitted as a PRIMARY KEY, and a
     * mixed/ordered keys array still yields the real primary regardless of order.
     *
     * @param array<string, mixed> $descriptor
     *
     * @return list<string>
     */
    private function primaryKeyColumns(array $descriptor): array
    {
        foreach ($descriptor['keys'] ?? [] as $key) {
            if (!is_array($key)) {
                continue;
            }
            if (($key['type'] ?? null) !== 'primary') {
                continue;
            }
            $fields = $key['fields'] ?? $key['columns'] ?? [];
            $fields = is_array($fields) ? array_values(array_map('strval', $fields)) : [];

            if ($fields !== []) {
                return $fields;
            }
        }

        return [];
    }
}
