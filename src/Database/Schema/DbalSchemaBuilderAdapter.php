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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexedColumn;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Exception\MiddagPersistenceException;

/**
 * Engine-agnostic DDL adapter that delegates to doctrine/dbal.
 *
 * One adapter for every database DBAL supports (PostgreSQL, MySQL/MariaDB,
 * SQLite, SQL Server, Oracle…): DBAL emits the correct per-engine DDL from the
 * platform-agnostic MIDDAG schema descriptor, so PostgreSQL gets real `SERIAL`/
 * identity columns and boolean types instead of the MySQL-flavoured output of
 * {@see MysqlSchemaBuilderAdapter}.
 *
 * Opt-in: install `doctrine/dbal` ^4.4.5 (suggested) and bind a DBAL {@see Connection}.
 * The hand-rolled {@see MysqlSchemaBuilderAdapter}/{@see SqliteSchemaBuilderAdapter}
 * remain as zero-dependency fallbacks; bind this one on the same
 * {@see SchemaBuilderAdapterInterface} seam to gain multi-engine coverage.
 *
 * @api
 */
final readonly class DbalSchemaBuilderAdapter implements SchemaBuilderAdapterInterface
{
    public function __construct(private Connection $connection) {}

    public function createTable(array $descriptor): void
    {
        $tableName = $this->identifier((string) $descriptor['name'], 'table name');

        // Idempotent, mirroring the bespoke adapters' CREATE TABLE IF NOT EXISTS.
        if ($this->tableExists($tableName)) {
            return;
        }

        $editor = Table::editor()->setQuotedName($tableName);
        $sequenceKey = null;

        foreach ($descriptor['columns'] ?? [] as $col) {
            $editor->addColumn($this->buildColumn($col));

            if (!empty($col['sequence'])) {
                $sequenceKey = $this->identifier((string) $col['name'], 'column name');
            }
        }

        // A sequence column owns the PRIMARY KEY (autoincrement must be keyed);
        // otherwise honour a composite PK declared in descriptor['keys'].
        $primaryKey = $sequenceKey !== null ? [$sequenceKey] : $this->primaryKeyColumns($descriptor);

        if ($primaryKey !== []) {
            $editor->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setQuotedColumnNames(...$primaryKey)->create(),
            );
        }

        foreach ($descriptor['indexes'] ?? [] as $index) {
            $editor->addIndex($this->buildIndex($tableName, $index));
        }

        $this->connection->createSchemaManager()->createTable($editor->create());
    }

    public function dropTable(string $tableName): void
    {
        if ($this->tableExists($tableName)) {
            $this->connection->createSchemaManager()->dropTable($this->connection->quoteSingleIdentifier($tableName));
        }
    }

    public function addColumn(string $tableName, array $column): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        $current = $this->introspect($tableName);

        $schemaManager->alterTable(new TableDiff($current, addedColumns: [$this->buildColumn($column)]));
    }

    public function dropColumn(string $tableName, string $columnName): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        $current = $this->introspect($tableName);

        $column = $this->findColumn($current, $columnName);

        if (!$column instanceof Column) {
            return;
        }

        $schemaManager->alterTable(new TableDiff($current, droppedColumns: [$column]));
    }

    public function addIndex(string $tableName, array $index): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        $current = $this->introspect($tableName);

        $schemaManager->alterTable(new TableDiff($current, addedIndexes: [$this->buildIndex($tableName, $index)]));
    }

    public function dropIndex(string $tableName, string $indexName, array $fields = []): void
    {
        // Identifier-based adapter: dbal resolves the index by name; $fields is
        // only consumed by field-set adapters (Moodle xmldb).
        // The fitted table-qualified name comes first (what createTable() and
        // addIndex() emit); the other candidates match names stored before
        // names were fitted or qualified (see IndexName::dropCandidates()).
        $schemaManager = $this->connection->createSchemaManager();
        $current = $this->introspect($tableName);

        foreach (IndexName::dropCandidates($tableName, $indexName, IndexName::POSTGRESQL_MAX_BYTES) as $candidate) {
            if ($current->hasIndex($candidate)) {
                $schemaManager->alterTable(new TableDiff($current, droppedIndexes: [$current->getIndex($candidate)]));

                return;
            }
        }
    }

    public function tableExists(string $tableName): bool
    {
        // Not SchemaManager::tableExists(): it compares the names it lists
        // lower-cased, and lists a mixed-case PostgreSQL table with its quotes.
        $caseSensitive = $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform;

        foreach ($this->connection->createSchemaManager()->introspectTableNames() as $name) {
            $existing = $name->getUnqualifiedName()->getValue();

            if ($caseSensitive ? $existing === $tableName : strcasecmp($existing, $tableName) === 0) {
                return true;
            }
        }

        return false;
    }

    public function indexExistsOnColumns(string $tableName, array $columns): bool
    {
        if (!$this->tableExists($tableName)) {
            return false;
        }

        // Same case rule as findColumn(): exact on PostgreSQL, folded elsewhere.
        $caseSensitive = $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        $fold = static fn (string $name): string => $caseSensitive ? $name : strtolower($name);
        $wanted = array_map($fold, $columns);

        foreach ($this->introspect($tableName)->getIndexes() as $index) {
            $indexed = array_map(
                static fn (IndexedColumn $column): string => $fold($column->getColumnName()->getIdentifier()->getValue()),
                $index->getIndexedColumns(),
            );

            if ($indexed === $wanted) {
                return true;
            }
        }

        return false;
    }

    public function columnExists(string $tableName, string $columnName): bool
    {
        return $this->tableExists($tableName)
            && $this->findColumn($this->introspect($tableName), $columnName) instanceof Column;
    }

    /**
     * Introspect $tableName through the schema manager, with its name guarded.
     *
     * @throws MiddagPersistenceException when $tableName is empty
     */
    private function introspect(string $tableName): Table
    {
        return $this->connection->createSchemaManager()->introspectTableByQuotedName(
            $this->identifier($tableName, 'table name'),
        );
    }

    /**
     * Guard an identifier a DBAL schema editor requires to be non-empty.
     *
     * The editors reject an empty name with a TypeError from inside DBAL; a
     * descriptor (or a caller) that supplies one is malformed, so fail with the
     * library's own exception and name the identifier that was empty.
     *
     * @return non-empty-string
     *
     * @throws MiddagPersistenceException when $value is empty
     */
    private function identifier(string $value, string $what): string
    {
        if ($value === '') {
            throw new MiddagPersistenceException(sprintf('A %s cannot be empty.', $what));
        }

        return $value;
    }

    /**
     * The column named $columnName by the same rule as {@see self::tableExists()}:
     * exact on PostgreSQL (a quoted name keeps its case), case-insensitive on
     * the engines that fold names. Not Table::hasColumn(), which ignores case
     * everywhere.
     */
    private function findColumn(Table $table, string $columnName): ?Column
    {
        $caseSensitive = $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform;

        foreach ($table->getColumns() as $column) {
            $existing = $column->getObjectName()->getIdentifier()->getValue();

            if ($caseSensitive ? $existing === $columnName : strcasecmp($existing, $columnName) === 0) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Map a MIDDAG column descriptor to its DBAL type name.
     *
     * @param array<string, mixed> $col
     */
    private function mapType(array $col): string
    {
        return match (strtolower((string) ($col['type'] ?? 'text'))) {
            'int', 'integer' => Types::INTEGER,
            'bigint' => Types::BIGINT,
            'smallint' => Types::SMALLINT,
            'char', 'varchar' => Types::STRING,
            'text', 'longtext' => Types::TEXT,
            'float', 'number' => Types::FLOAT,
            'decimal', 'numeric' => Types::DECIMAL,
            // The immutable types emit the same DDL as the mutable ones; the
            // adapter only writes schema, it never converts values.
            'datetime' => Types::DATETIME_IMMUTABLE,
            'date' => Types::DATE_IMMUTABLE,
            'boolean', 'bool' => Types::BOOLEAN,
            'blob', 'binary' => Types::BLOB,
            default => Types::TEXT,
        };
    }

    /**
     * Build the DBAL column from a MIDDAG column descriptor.
     *
     * @param array<string, mixed> $col
     */
    private function buildColumn(array $col): Column
    {
        $type = strtolower((string) ($col['type'] ?? 'text'));
        $editor = Column::editor()
            ->setQuotedName($this->identifier((string) $col['name'], 'column name'))
            ->setTypeName($this->mapType($col))
            ->setNotNull(!empty($col['notnull']));

        if (!empty($col['sequence'])) {
            $editor->setAutoincrement(true)->setNotNull(true);
        } elseif (array_key_exists('default', $col)) {
            $editor->setDefaultValue($col['default']);
        }

        if (in_array($type, ['char', 'varchar'], true)) {
            $editor->setLength((int) ($col['length'] ?? 255));
        }

        if (in_array($type, ['decimal', 'numeric'], true)) {
            $editor->setPrecision((int) ($col['length'] ?? 10))->setScale((int) ($col['decimals'] ?? 2));
        }

        return $editor->create();
    }

    /**
     * Qualify a descriptor's (table-local) index name with the table name so the
     * emitted DDL is globally unique. MIDDAG descriptors name indexes per table
     * (idiomatic for MySQL/Moodle, whose index namespace is per-table), but the
     * engines this adapter targets — PostgreSQL, SQLite — namespace indexes per
     * schema, so a bare name reused across tables (e.g. `status`, `userid`)
     * collides. Prefixing with the table keeps the descriptors engine-neutral
     * while the DDL stays valid everywhere. The name is fitted to 63 bytes
     * (PostgreSQL's limit, the lowest of the engines DBAL targets) with a short
     * hash suffix, so the engine never truncates it behind our back and
     * dropIndex() computes the same name. Returns null when the descriptor
     * names no index.
     *
     * @param array<string, mixed> $index
     */
    private function qualifiedIndexName(string $tableName, array $index): ?string
    {
        $name = (string) ($index['name'] ?? '');

        return $name === '' ? null : IndexName::qualified($tableName, $name, IndexName::POSTGRESQL_MAX_BYTES);
    }

    /**
     * Build an index for $tableName from a descriptor entry, named by the same
     * rule in createTable() and addIndex(): a fresh install and an upgrade end
     * up with the same index name, and a short name reused by two tables does
     * not collide on schema-wide index namespaces. An unnamed index gets the
     * name DBAL generated for it before the adapter used the schema editors
     * ({@see IndexName::generated()}), so indexes already deployed keep it.
     *
     * @param array<string, mixed> $index
     */
    private function buildIndex(string $tableName, array $index): Index
    {
        $fields = $this->indexFields($index);
        $unique = !empty($index['unique']);
        $name = $this->identifier(
            $this->qualifiedIndexName($tableName, $index)
                ?? IndexName::generated($tableName, $fields, $unique, IndexName::POSTGRESQL_MAX_BYTES),
            'index name',
        );

        return Index::editor()
            ->setUnquotedName($name)
            ->setQuotedColumnNames(...$fields)
            ->setType($unique ? IndexType::UNIQUE : IndexType::REGULAR)
            ->create();
    }

    /**
     * Resolve index column names, tolerating both descriptor keys in use
     * ('fields' in the MySQL adapter, 'columns' in the SQLite adapter). An
     * index with no resolvable columns is a malformed descriptor: throw rather
     * than hand DBAL an empty column list.
     *
     * @param array<string, mixed> $index
     *
     * @return list<non-empty-string>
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

        return array_map(fn (string $field): string => $this->identifier($field, 'index column name'), $fields);
    }

    /**
     * Composite PRIMARY KEY columns from descriptor['keys'] (entries explicitly
     * typed 'primary'). Returns [] when none — the caller then falls back to the
     * sequence-derived single-column key.
     *
     * Only an explicit `type => 'primary'` is treated as the primary key. Other
     * entries — foreign keys, or keys with no `type` — are skipped, so a foreign
     * key declared without a type is never mis-emitted as a PRIMARY KEY, and a
     * mixed/ordered keys array still yields the real primary regardless of order.
     *
     * @param array<string, mixed> $descriptor
     *
     * @return list<non-empty-string>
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
                return array_map(fn (string $field): string => $this->identifier($field, 'primary key column name'), $fields);
            }
        }

        return [];
    }
}
