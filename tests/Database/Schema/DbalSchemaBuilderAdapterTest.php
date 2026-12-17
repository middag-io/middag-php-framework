<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Schema;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Index;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\IndexName;
use Middag\Framework\Exception\MiddagPersistenceException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Exercises the adapter against a real (in-memory SQLite) DBAL connection, so the
 * descriptor→DBAL mapping and the introspect-and-alter flow are genuinely run.
 *
 * @internal
 */
#[CoversClass(DbalSchemaBuilderAdapter::class)]
#[CoversClass(IndexName::class)]
final class DbalSchemaBuilderAdapterTest extends TestCase
{
    private Connection $connection;

    private DbalSchemaBuilderAdapter $adapter;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->adapter = new DbalSchemaBuilderAdapter($this->connection);
    }

    public function testCreateTableMaterializesColumnsAndIndex(): void
    {
        $this->adapter->createTable($this->descriptor());

        self::assertTrue($this->adapter->tableExists('middag_widget'));
        self::assertTrue($this->adapter->columnExists('middag_widget', 'id'));
        self::assertTrue($this->adapter->columnExists('middag_widget', 'title'));
        self::assertTrue(
            $this->connection->createSchemaManager()->introspectTable('middag_widget')->hasIndex('middag_widget_idx_widget_title'),
        );
    }

    public function testCreateTableIsIdempotent(): void
    {
        $this->adapter->createTable($this->descriptor());
        $this->adapter->createTable($this->descriptor());

        self::assertTrue($this->adapter->tableExists('middag_widget'));
    }

    public function testAddAndDropColumn(): void
    {
        $this->adapter->createTable($this->descriptor());

        $this->adapter->addColumn('middag_widget', ['name' => 'note', 'type' => 'text']);
        self::assertTrue($this->adapter->columnExists('middag_widget', 'note'));

        $this->adapter->dropColumn('middag_widget', 'note');
        self::assertFalse($this->adapter->columnExists('middag_widget', 'note'));
    }

    public function testAddAndDropIndex(): void
    {
        $this->adapter->createTable($this->descriptor());
        $schemaManager = $this->connection->createSchemaManager();

        $this->adapter->addIndex('middag_widget', ['name' => 'idx_widget_active', 'fields' => ['active']]);
        self::assertTrue($schemaManager->introspectTable('middag_widget')->hasIndex('middag_widget_idx_widget_active'));

        $this->adapter->dropIndex('middag_widget', 'idx_widget_active');
        self::assertFalse($schemaManager->introspectTable('middag_widget')->hasIndex('middag_widget_idx_widget_active'));
    }

    public function testAddIndexAcceptsTheSameShortNameOnTwoTables(): void
    {
        foreach (['orders', 'invoices'] as $table) {
            $this->adapter->createTable([
                'name' => $table,
                'columns' => [
                    ['name' => 'id', 'type' => 'int', 'sequence' => true],
                    ['name' => 'status', 'type' => 'int'],
                ],
            ]);
            $this->adapter->addIndex($table, ['name' => 'status', 'fields' => ['status']]);
        }

        $schemaManager = $this->connection->createSchemaManager();
        self::assertTrue($schemaManager->introspectTable('orders')->hasIndex('orders_status'));
        self::assertTrue($schemaManager->introspectTable('invoices')->hasIndex('invoices_status'));
    }

    public function testCreateTableAndAddIndexGiveTheSameIndexName(): void
    {
        $index = ['name' => 'status', 'fields' => ['status']];
        $columns = [
            ['name' => 'id', 'type' => 'int', 'sequence' => true],
            ['name' => 'status', 'type' => 'int'],
        ];

        // Fresh install: the index comes with the table.
        $this->adapter->createTable(['name' => 'fresh', 'columns' => $columns, 'indexes' => [$index]]);
        // Upgrade: the table exists first, the index is added later.
        $this->adapter->createTable(['name' => 'upgraded', 'columns' => $columns]);
        $this->adapter->addIndex('upgraded', $index);

        $schemaManager = $this->connection->createSchemaManager();
        self::assertSame(
            ['fresh_status'],
            $this->secondaryIndexNames($schemaManager->introspectTable('fresh')->getIndexes()),
        );
        self::assertSame(
            ['upgraded_status'],
            $this->secondaryIndexNames($schemaManager->introspectTable('upgraded')->getIndexes()),
        );
    }

    public function testUnnamedIndexGetsTheSameNameOnFreshInstallAndUpgrade(): void
    {
        $index = ['fields' => ['status']];
        $columns = [
            ['name' => 'id', 'type' => 'int', 'sequence' => true],
            ['name' => 'status', 'type' => 'int'],
        ];

        $this->adapter->createTable(['name' => 'jobs', 'columns' => $columns, 'indexes' => [$index]]);
        $fresh = $this->secondaryIndexNames($this->connection->createSchemaManager()->introspectTable('jobs')->getIndexes());
        $this->adapter->dropTable('jobs');

        $this->adapter->createTable(['name' => 'jobs', 'columns' => $columns]);
        $this->adapter->addIndex('jobs', $index);

        $upgraded = $this->secondaryIndexNames($this->connection->createSchemaManager()->introspectTable('jobs')->getIndexes());

        self::assertCount(1, $fresh);
        self::assertSame($fresh, $upgraded);
    }

    public function testUnnamedIndexesKeepTheNamesDbalGeneratedForThem(): void
    {
        // The literal names DBAL's Table::addIndex()/addUniqueIndex() generated
        // for these indexes: databases created before the adapter named them
        // itself carry them, so a fresh install and an upgrade must match.
        $expected = ['idx_a8936dc57b00651c', 'uniq_a8936dc5bf3967507b00651c'];
        $columns = [
            ['name' => 'id', 'type' => 'int', 'sequence' => true],
            ['name' => 'status', 'type' => 'int'],
        ];
        $indexes = [['fields' => ['status']], ['fields' => ['id', 'status'], 'unique' => true]];

        $this->adapter->createTable(['name' => 'jobs', 'columns' => $columns, 'indexes' => $indexes]);
        $fresh = $this->secondaryIndexNames($this->connection->createSchemaManager()->introspectTable('jobs')->getIndexes());
        $this->adapter->dropTable('jobs');

        $this->adapter->createTable(['name' => 'jobs', 'columns' => $columns]);
        foreach ($indexes as $index) {
            $this->adapter->addIndex('jobs', $index);
        }
        $upgraded = $this->secondaryIndexNames($this->connection->createSchemaManager()->introspectTable('jobs')->getIndexes());

        self::assertSame($expected, $fresh);
        self::assertSame($expected, $upgraded);
    }

    public function testDropIndexStillDropsAnIndexThatCarriesTheShortName(): void
    {
        // Indexes added by addIndex() before the name was table-qualified
        // carry the short name; dropIndex() must still find them.
        $this->adapter->createTable($this->descriptor());
        $this->connection->executeStatement('CREATE INDEX idx_legacy ON middag_widget (active)');

        $this->adapter->dropIndex('middag_widget', 'idx_legacy');

        self::assertFalse(
            $this->connection->createSchemaManager()->introspectTable('middag_widget')->hasIndex('idx_legacy'),
        );
    }

    public function testALongIndexNameIsFittedOnCreateAndDroppedByTheSameName(): void
    {
        $table = 'middag_long_table_name_for_index_limit';
        $index = 'idx_a_rather_long_descriptor_index_name';
        $fitted = IndexName::qualified($table, $index, IndexName::POSTGRESQL_MAX_BYTES);
        self::assertGreaterThan(63, strlen($table . '_' . $index));

        $this->adapter->createTable($this->longDescriptor($table, [['name' => $index, 'fields' => ['status']]]));
        $schemaManager = $this->connection->createSchemaManager();
        self::assertSame([$fitted], $this->secondaryIndexNames($schemaManager->introspectTable($table)->getIndexes()));

        $this->adapter->dropIndex($table, $index);
        self::assertSame([], $this->secondaryIndexNames($schemaManager->introspectTable($table)->getIndexes()));

        $this->adapter->addIndex($table, ['name' => $index, 'fields' => ['status']]);
        self::assertSame([$fitted], $this->secondaryIndexNames($schemaManager->introspectTable($table)->getIndexes()));
    }

    public function testThePostgresqlDdlKeepsTheIndexNameWithin63Bytes(): void
    {
        // No PostgreSQL in CI: check the DDL DBAL's PostgreSQL platform emits
        // for the table the adapter built, so the server has nothing to truncate.
        $table = 'middag_long_table_name_for_index_limit';
        $index = 'idx_a_rather_long_descriptor_index_name';
        $this->adapter->createTable($this->longDescriptor($table, [['name' => $index, 'fields' => ['status']]]));
        $built = $this->connection->createSchemaManager()->introspectTable($table);

        $sql = implode(";\n", (new PostgreSQLPlatform())->getCreateTableSQL($built));

        self::assertSame(1, preg_match('/CREATE INDEX (\S+) ON/', $sql, $match));
        self::assertSame(IndexName::qualified($table, $index, IndexName::POSTGRESQL_MAX_BYTES), $match[1]);
        self::assertLessThanOrEqual(63, strlen($match[1]));
    }

    public function testDropIndexDropsALongIndexStoredUnderALegacyName(): void
    {
        $table = 'middag_long_table_name_for_index_limit';
        $index = 'idx_a_rather_long_descriptor_index_name';
        $qualified = $table . '_' . $index;
        $this->adapter->createTable($this->longDescriptor($table, []));
        $schemaManager = $this->connection->createSchemaManager();

        // The full name, as SQLite stored it before names were fitted.
        $this->connection->executeStatement(sprintf('CREATE INDEX %s ON %s (status)', $qualified, $table));
        $this->adapter->dropIndex($table, $index);
        self::assertSame([], $this->secondaryIndexNames($schemaManager->introspectTable($table)->getIndexes()));

        // The name clipped to 63 bytes, as PostgreSQL silently stored it.
        $this->connection->executeStatement(sprintf('CREATE INDEX %s ON %s (status)', substr($qualified, 0, 63), $table));
        $this->adapter->dropIndex($table, $index);
        self::assertSame([], $this->secondaryIndexNames($schemaManager->introspectTable($table)->getIndexes()));
    }

    public function testIndexExistsOnColumnsMatchesTheOrderedColumnSet(): void
    {
        $this->adapter->createTable($this->descriptor());
        $this->adapter->addColumn('middag_widget', ['name' => 'note', 'type' => 'text']);
        $this->adapter->addIndex('middag_widget', ['name' => 'idx_pair', 'fields' => ['title', 'active']]);

        self::assertTrue($this->adapter->indexExistsOnColumns('middag_widget', ['title', 'active']));
        self::assertFalse($this->adapter->indexExistsOnColumns('middag_widget', ['active', 'title']));
        self::assertFalse($this->adapter->indexExistsOnColumns('middag_widget', ['note']));
        self::assertFalse($this->adapter->indexExistsOnColumns('absent_table', ['title']));
    }

    public function testDropTable(): void
    {
        $this->adapter->createTable($this->descriptor());
        self::assertTrue($this->adapter->tableExists('middag_widget'));

        $this->adapter->dropTable('middag_widget');
        self::assertFalse($this->adapter->tableExists('middag_widget'));
    }

    public function testColumnExistsFalseForMissingTable(): void
    {
        self::assertFalse($this->adapter->columnExists('nonexistent', 'whatever'));
    }

    public function testCreateTableToleratesColumnsKeyForIndex(): void
    {
        $this->adapter->createTable([
            'name' => 'widget2',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'label', 'type' => 'varchar', 'length' => 50],
            ],
            // SQLite-style 'columns' key must work on the DBAL adapter too.
            'indexes' => [
                ['name' => 'idx_widget2_label', 'columns' => ['label']],
            ],
        ]);

        self::assertTrue(
            $this->connection->createSchemaManager()->introspectTable('widget2')->hasIndex('widget2_idx_widget2_label'),
        );
    }

    public function testCreateTableEmitsCompositePrimaryKeyFromKeys(): void
    {
        $this->adapter->createTable([
            'name' => 'pivot',
            'columns' => [
                ['name' => 'a_id', 'type' => 'bigint', 'notnull' => true],
                ['name' => 'b_id', 'type' => 'bigint', 'notnull' => true],
            ],
            'keys' => [
                ['type' => 'primary', 'fields' => ['a_id', 'b_id']],
            ],
        ]);

        // Introspect via PRAGMA to avoid DBAL's deprecated getPrimaryKey() API.
        $pk = [];
        foreach ($this->connection->fetchAllAssociative('PRAGMA table_info(pivot)') as $row) {
            if ((int) $row['pk'] > 0) {
                $pk[(int) $row['pk']] = (string) $row['name'];
            }
        }
        ksort($pk);

        self::assertSame(['a_id', 'b_id'], array_values($pk));
    }

    public function testCreateTableThrowsWhenIndexHasNoColumns(): void
    {
        $this->expectException(MiddagPersistenceException::class);
        $this->adapter->createTable([
            'name' => 'broken',
            'columns' => [['name' => 'id', 'type' => 'bigint', 'sequence' => true]],
            'indexes' => [['name' => 'idx_broken_nope']],
        ]);
    }

    public function testCreateTableThrowsWhenTheTableNameIsEmpty(): void
    {
        $this->expectException(MiddagPersistenceException::class);
        $this->expectExceptionMessage('A table name cannot be empty.');
        $this->adapter->createTable([
            'name' => '',
            'columns' => [['name' => 'id', 'type' => 'bigint', 'sequence' => true]],
        ]);
    }

    public function testCreateTableThrowsWhenAColumnNameIsEmpty(): void
    {
        $this->expectException(MiddagPersistenceException::class);
        $this->expectExceptionMessage('A column name cannot be empty.');
        $this->adapter->createTable([
            'name' => 'middag_nameless',
            'columns' => [['name' => '', 'type' => 'text']],
        ]);
    }

    public function testAddColumnThrowsWhenTheTableNameIsEmpty(): void
    {
        $this->expectException(MiddagPersistenceException::class);
        $this->expectExceptionMessage('A table name cannot be empty.');
        $this->adapter->addColumn('', ['name' => 'title', 'type' => 'text']);
    }

    public function testCreateTableMapsEveryColumnTypeIncludingDecimalPrecision(): void
    {
        $this->adapter->createTable([
            'name' => 'types_dbal',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'c_int', 'type' => 'int'],
                ['name' => 'c_integer', 'type' => 'integer'],
                ['name' => 'c_smallint', 'type' => 'smallint'],
                ['name' => 'c_char', 'type' => 'char'],
                ['name' => 'c_varchar', 'type' => 'varchar', 'length' => 64],
                ['name' => 'c_text', 'type' => 'text'],
                ['name' => 'c_longtext', 'type' => 'longtext'],
                ['name' => 'c_float', 'type' => 'float'],
                ['name' => 'c_number', 'type' => 'number'],
                ['name' => 'c_decimal', 'type' => 'decimal'],
                ['name' => 'c_numeric', 'type' => 'numeric', 'length' => 8, 'decimals' => 4],
                ['name' => 'c_datetime', 'type' => 'datetime'],
                ['name' => 'c_date', 'type' => 'date'],
                ['name' => 'c_boolean', 'type' => 'boolean'],
                ['name' => 'c_bool', 'type' => 'bool'],
                ['name' => 'c_blob', 'type' => 'blob'],
                ['name' => 'c_binary', 'type' => 'binary'],
                ['name' => 'c_unknown', 'type' => 'weird'],
                ['name' => 'c_untyped'],
            ],
        ]);

        $table = $this->connection->createSchemaManager()->introspectTable('types_dbal');
        foreach (['c_int', 'c_smallint', 'c_char', 'c_decimal', 'c_numeric', 'c_datetime', 'c_boolean', 'c_blob', 'c_unknown', 'c_untyped'] as $column) {
            self::assertTrue($table->hasColumn($column), 'missing column ' . $column);
        }
    }

    public function testDropColumnIsNoOpWhenColumnAbsent(): void
    {
        $this->adapter->createTable($this->descriptor());

        // No such column → early return, no exception, table untouched.
        $this->adapter->dropColumn('middag_widget', 'ghost');

        self::assertTrue($this->adapter->columnExists('middag_widget', 'title'));
    }

    public function testDropIndexIsNoOpWhenIndexAbsent(): void
    {
        $this->adapter->createTable($this->descriptor());

        // No such index → early return, no exception.
        $this->adapter->dropIndex('middag_widget', 'idx_missing');

        self::assertTrue(
            $this->connection->createSchemaManager()->introspectTable('middag_widget')->hasIndex('middag_widget_idx_widget_title'),
        );
    }

    public function testCreateTableEmitsAUniqueIndex(): void
    {
        $this->adapter->createTable([
            'name' => 'uqdemo',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'slug', 'type' => 'varchar', 'length' => 40],
            ],
            'indexes' => [
                ['name' => 'slug', 'columns' => ['slug'], 'unique' => true],
            ],
        ]);

        $index = $this->connection->createSchemaManager()->introspectTable('uqdemo')->getIndex('uqdemo_slug');
        self::assertTrue($index->isUnique());
    }

    public function testPrimaryKeyColumnsSkipsNonArrayAndNonPrimaryKeyEntries(): void
    {
        $this->adapter->createTable([
            'name' => 'nokey',
            'columns' => [
                ['name' => 'a', 'type' => 'bigint', 'notnull' => true],
                ['name' => 'b', 'type' => 'bigint', 'notnull' => true],
            ],
            'keys' => [
                'not-an-array',
                ['type' => 'foreign', 'fields' => ['a'], 'reftable' => 'other'],
            ],
        ]);

        // No 'primary' entry + no sequence column → the table has no primary key.
        $pk = [];
        foreach ($this->connection->fetchAllAssociative('PRAGMA table_info(nokey)') as $row) {
            if ((int) $row['pk'] > 0) {
                $pk[] = (string) $row['name'];
            }
        }

        self::assertSame([], $pk);
    }

    /**
     * @return array<string, mixed>
     */
    private function descriptor(): array
    {
        return [
            'name' => 'middag_widget',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'title', 'type' => 'varchar', 'length' => 120, 'notnull' => true],
                ['name' => 'active', 'type' => 'boolean', 'default' => 0],
            ],
            'indexes' => [
                ['name' => 'idx_widget_title', 'fields' => ['title']],
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $indexes
     *
     * @return array<string, mixed>
     */
    private function longDescriptor(string $table, array $indexes): array
    {
        return [
            'name' => $table,
            'columns' => [
                ['name' => 'id', 'type' => 'int', 'sequence' => true],
                ['name' => 'status', 'type' => 'int'],
            ],
            'indexes' => $indexes,
        ];
    }

    /**
     * @param array<string, Index> $indexes
     *
     * @return list<string>
     */
    private function secondaryIndexNames(array $indexes): array
    {
        $names = [];

        foreach ($indexes as $index) {
            if (!$index->isPrimary()) {
                $names[] = strtolower($index->getName());
            }
        }

        sort($names);

        return $names;
    }
}
