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
        DescriptorFields::check($descriptor);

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

    public function dropIndex(string $tableName, string $indexName, array $fields): void
    {
        DescriptorFields::ofIndex(['name' => $indexName, 'fields' => $fields], $tableName);

        if (!$this->tableExists($tableName)) {
            return;
        }

        // createTable() and addIndex() emit the fitted table-qualified name.
        $schemaManager = $this->connection->createSchemaManager();
        $current = $this->introspect($tableName);
        $name = IndexName::toDrop($tableName, $indexName, IndexName::POSTGRESQL_MAX_BYTES);
        $exact = $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        // DBAL leaves the expressions out: an index over `lower(a), b` would look like one over `b`.
        $withExpression = !$exact ? [] : $this->connection->fetchFirstColumn(
            'SELECT a.attname FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid CROSS JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k(attnum, ord)'
            . ' LEFT JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.attnum'
            . ' WHERE i.indrelid = to_regclass(?) AND c.relname = ? AND i.indexprs IS NOT NULL ORDER BY k.ord',
            [$this->connection->quoteSingleIdentifier($tableName), $name],
        );

        if ($withExpression !== []) {
            DescriptorFields::refuseAnotherIndex($tableName, $indexName, $fields, $withExpression, $exact);
        }

        $columnsOf = static fn (string $index): array => array_map(
            static fn (IndexedColumn $column): string => $column->getColumnName()->getIdentifier()->getValue(),
            $current->getIndex($index)->getIndexedColumns(),
        );

        if ($current->hasIndex($name)) {
            DescriptorFields::refuseAnotherIndex($tableName, $indexName, $fields, $columnsOf($name), $exact);
            $schemaManager->alterTable(new TableDiff($current, droppedIndexes: [$current->getIndex($name)]));
        } elseif (strtolower($indexName) !== 'primary' && $current->hasIndex($indexName)) {
            // DBAL lists the primary key as an index of the name "primary".
            DescriptorFields::refuseIndexWithoutTheTable($tableName, $indexName, $name, $fields, $columnsOf($indexName), $exact);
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
        $fields = $this->indexFields($index, $tableName);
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
     * @param array<string, mixed> $index
     *
     * @return non-empty-list<non-empty-string>
     *
     * @throws MiddagPersistenceException when the index names no column, or uses `columns`
     */
    private function indexFields(array $index, string $tableName): array
    {
        return array_map(fn (string $field): string => $this->identifier($field, 'index column name'), DescriptorFields::ofIndex($index, $tableName));
    }

    /**
     * @param array<string, mixed> $descriptor
     *
     * @return list<non-empty-string>
     */
    private function primaryKeyColumns(array $descriptor): array
    {
        return array_map(fn (string $field): string => $this->identifier($field, 'primary key column name'), DescriptorFields::ofPrimaryKey($descriptor));
    }
}
