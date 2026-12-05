<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Matrix;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\MysqlSchemaBuilderAdapter;
use Middag\Framework\Persistence\Query\QueryBuilder;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The schema builder and the query builder name things the same way: a table
 * and columns it creates with a mixed-case or reserved-word name are the ones
 * the query builder and the PDO adapter then read and write. Skipped without
 * MIDDAG_TEST_DSN.
 *
 * @internal
 */
#[CoversNothing]
final class QuotedSchemaMatrixTest extends TestCase
{
    private const string TABLE = 'middagMatrixQuoted';

    private DbalSchemaBuilderAdapter $ddl;

    private ConnectionAdapterInterface $connection;

    protected function setUp(): void
    {
        MatrixConnection::requireDsn();

        $this->ddl = new DbalSchemaBuilderAdapter(MatrixConnection::dbal());
        $this->connection = new PdoConnectionAdapter(MatrixConnection::pdo());
        $this->ddl->dropTable(self::TABLE);
        $this->ddl->createTable([
            'name' => self::TABLE,
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'createdAt', 'type' => 'bigint', 'notnull' => true],
                ['name' => 'order', 'type' => 'int'],
            ],
            'indexes' => [['name' => 'idx_created', 'fields' => ['createdAt', 'order']]],
        ]);
    }

    protected function tearDown(): void
    {
        if (MatrixConnection::dsn() !== null) {
            $this->ddl->dropTable(self::TABLE);
        }
    }

    #[Test]
    public function aMixedCaseAndAReservedWordColumnAreReadableByTheQueryBuilder(): void
    {
        $id = $this->rows()->insertGetId(['createdAt' => 5, 'order' => 2]);
        $this->rows()->insert(['createdAt' => 6, 'order' => 1]);

        $this->rows()->where('id', $id)->update(['createdAt' => 7, 'order' => 3]);

        $first = $this->rows()->where('createdAt', 7)->first();
        self::assertIsArray($first);
        self::assertSame(3, (int) $first['order']);
        self::assertSame(7, (int) $first['createdAt']);
        self::assertSame([1, 3], array_map(
            static fn (array $row): int => (int) $row['order'],
            $this->rows()->orderBy('order')->get(),
        ));
    }

    #[Test]
    public function thePdoAdapterWritesTheSameColumns(): void
    {
        $id = $this->connection->insert(self::TABLE, ['createdAt' => 1, 'order' => 9]);
        $this->connection->update(self::TABLE, ['id' => $id, 'createdAt' => 2, 'order' => 8]);

        $row = $this->rows()->where('id', $id)->first();
        self::assertIsArray($row);
        self::assertSame(2, (int) $row['createdAt']);
        self::assertSame(8, (int) $row['order']);
    }

    #[Test]
    public function alterOperationsAddressTheSameQuotedNames(): void
    {
        self::assertTrue($this->ddl->tableExists(self::TABLE));
        self::assertTrue($this->ddl->columnExists(self::TABLE, 'createdAt'));
        self::assertTrue($this->ddl->indexExistsOnColumns(self::TABLE, ['createdAt', 'order']));

        $this->ddl->addColumn(self::TABLE, ['name' => 'updatedAt', 'type' => 'bigint']);
        $this->ddl->addIndex(self::TABLE, ['name' => 'idx_updated', 'fields' => ['updatedAt']]);
        self::assertTrue($this->ddl->columnExists(self::TABLE, 'updatedAt'));
        self::assertTrue($this->ddl->indexExistsOnColumns(self::TABLE, ['updatedAt']));

        $this->rows()->insert(['createdAt' => 1, 'updatedAt' => 4]);
        self::assertSame(4, (int) $this->rows()->where('updatedAt', 4)->value('updatedAt'));

        $this->ddl->dropIndex(self::TABLE, 'idx_updated');
        self::assertFalse($this->ddl->indexExistsOnColumns(self::TABLE, ['updatedAt']));

        $this->ddl->dropColumn(self::TABLE, 'updatedAt');
        self::assertFalse($this->ddl->columnExists(self::TABLE, 'updatedAt'));

        $this->ddl->dropTable(self::TABLE);
        self::assertFalse($this->ddl->tableExists(self::TABLE));
    }

    #[Test]
    public function aCompositePrimaryKeyOnMixedCaseColumnsIsCreated(): void
    {
        $table = 'middagMatrixQuotedPk';
        $this->ddl->dropTable($table);
        $this->ddl->createTable([
            'name' => $table,
            'columns' => [
                ['name' => 'userId', 'type' => 'int', 'notnull' => true],
                ['name' => 'groupId', 'type' => 'int', 'notnull' => true],
            ],
            'keys' => [['type' => 'primary', 'fields' => ['userId', 'groupId']]],
        ]);

        try {
            QueryBuilder::on($this->connection, $table)->insert(['userId' => 1, 'groupId' => 2]);
            self::assertSame(1, QueryBuilder::on($this->connection, $table)->count());
        } finally {
            $this->ddl->dropTable($table);
        }
    }

    #[Test]
    public function columnLookupsFollowTheSameCaseRuleAsTheTableLookup(): void
    {
        $postgres = MatrixConnection::driver() === 'pgsql';

        // PostgreSQL keeps a quoted name's case, so "createdat" is not "createdAt".
        self::assertSame(!$postgres, $this->ddl->columnExists(self::TABLE, 'createdat'));
        self::assertSame(!$postgres, $this->ddl->tableExists(strtolower(self::TABLE)));

        $this->ddl->addColumn(self::TABLE, ['name' => 'extraNote', 'type' => 'int']);
        $this->ddl->dropColumn(self::TABLE, 'EXTRANOTE');

        // The wrong-case name drops nothing on PostgreSQL and is the same
        // column elsewhere.
        self::assertSame($postgres, $this->ddl->columnExists(self::TABLE, 'extraNote'));

        $this->ddl->dropColumn(self::TABLE, 'extraNote');
        self::assertFalse($this->ddl->columnExists(self::TABLE, 'extraNote'));
    }

    #[Test]
    public function theMysqlFallbackAdapterQuotesReservedWordNamesInEveryStatement(): void
    {
        if (!in_array(MatrixConnection::driver(), ['mysql', 'mariadb'], true)) {
            self::markTestSkipped('The fallback adapter writes MySQL and MariaDB DDL.');
        }

        $adapter = new MysqlSchemaBuilderAdapter($this->connection);
        $table = 'group';
        $adapter->dropTable($table);

        try {
            $adapter->createTable([
                'name' => $table,
                'columns' => [
                    ['name' => 'id', 'type' => 'bigint', 'notnull' => true, 'sequence' => true],
                    ['name' => 'order', 'type' => 'int'],
                ],
                'indexes' => [['name' => 'idx_order', 'fields' => ['order']]],
            ]);
            self::assertTrue($adapter->tableExists($table));
            self::assertTrue($adapter->indexExistsOnColumns($table, ['order']));

            $adapter->addColumn($table, ['name' => 'select', 'type' => 'int']);
            $adapter->addIndex($table, ['name' => 'idx_select', 'fields' => ['select'], 'unique' => true]);
            self::assertTrue($adapter->columnExists($table, 'select'));

            $adapter->dropIndex($table, 'idx_select');
            $adapter->dropColumn($table, 'select');
            self::assertFalse($adapter->columnExists($table, 'select'));
        } finally {
            $adapter->dropTable($table);
        }

        self::assertFalse($adapter->tableExists($table));
    }

    #[Test]
    public function anIndexIsFoundOnTheColumnCaseTheEngineKeeps(): void
    {
        self::assertTrue($this->ddl->indexExistsOnColumns(self::TABLE, ['createdAt', 'order']));

        $caseKept = MatrixConnection::driver() === 'pgsql';

        // Same rule as columnExists(): exact on PostgreSQL, folded elsewhere.
        self::assertSame(!$caseKept, $this->ddl->columnExists(self::TABLE, 'createdat'));
        self::assertSame(!$caseKept, $this->ddl->indexExistsOnColumns(self::TABLE, ['createdat', 'order']));
    }

    private function rows(): QueryBuilder
    {
        return QueryBuilder::on($this->connection, self::TABLE);
    }
}
