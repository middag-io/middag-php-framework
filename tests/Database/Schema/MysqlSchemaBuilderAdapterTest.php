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

use Middag\Framework\Database\Contract\ConnectionInterface;
use Middag\Framework\Database\Schema\IndexName;
use Middag\Framework\Database\Schema\MysqlSchemaBuilderAdapter;
use Middag\Framework\Exception\MiddagPersistenceException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * dropIndex must emit MySQL-valid DDL (no `IF EXISTS`, which MySQL 8
 * rejects on DROP INDEX), do nothing for an index that does not exist, and hide no
 * failure of the database.
 *
 * @internal
 */
#[CoversClass(MysqlSchemaBuilderAdapter::class)]
#[CoversClass(IndexName::class)]
final class MysqlSchemaBuilderAdapterTest extends TestCase
{
    #[Test]
    public function dropIndexEmitsMysqlValidDdlWithoutIfExists(): void
    {
        $connection = $this->capturingConnection(['title']);
        (new MysqlSchemaBuilderAdapter($connection))->dropIndex('demo_tasks', 'idx_title', ['title']);

        self::assertSame(['DROP INDEX `idx_title` ON `demo_tasks`'], $connection->queries);
        self::assertStringNotContainsStringIgnoringCase('IF EXISTS', $connection->queries[0]);
    }

    #[Test]
    public function dropIndexRunsNothingForAnIndexThatDoesNotExist(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('fetchAll')->willReturn([]);
        $connection->expects(self::never())->method('execute');

        (new MysqlSchemaBuilderAdapter($connection))->dropIndex('demo_tasks', 'idx_title', ['title']);
    }

    /** MySQL gives the names as they were written, and does not tell their case apart. */
    #[Test]
    public function dropIndexComparesTheColumnsInTheirOrderAndNotTheirCase(): void
    {
        $rows = [['column_name' => 'Owner'], ['column_name' => 'state']];

        foreach ([[['owner', 'STATE'], 1], [['state', 'owner'], 0], [['owner'], 0]] as [$fields, $drops]) {
            $connection = $this->createMock(ConnectionInterface::class);
            $connection->method('fetchAll')->willReturn($rows);
            $connection->expects(self::exactly($drops))->method('execute');
            $said = '';

            try {
                (new MysqlSchemaBuilderAdapter($connection))->dropIndex('jobs', 'idx_owner', $fields);
            } catch (MiddagPersistenceException $exception) {
                $said = $exception->getMessage();
            }

            self::assertSame($drops === 1 ? '' : sprintf('The index "idx_owner" of the table "jobs" covers (Owner, state), and not (%s): nothing was dropped.', implode(', ', $fields)), $said);
        }
    }

    #[Test]
    public function aFailureOfTheDatabaseInDropIndexIsAnError(): void
    {
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('fetchAll')->willReturn([['column_name' => 'title']]);
        $connection->method('execute')->willThrowException(new RuntimeException('Lock wait timeout exceeded'));

        $this->expectExceptionMessage('Lock wait timeout exceeded');

        (new MysqlSchemaBuilderAdapter($connection))->dropIndex('demo_tasks', 'idx_title', ['title']);
    }

    #[Test]
    public function indexExistsOnColumnsComparesTheOrderedColumnSetWithinTheCurrentSchema(): void
    {
        $connection = new class implements ConnectionInterface {
            public string $sql = '';

            public function execute(string $sql, array $params = []): int
            {
                return 0;
            }

            public function fetch(string $sql, array $params = []): ?array
            {
                return null;
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                $this->sql = $sql;

                return [
                    ['index_name' => 'PRIMARY', 'column_name' => 'id'],
                    ['index_name' => 'statusclaimed', 'column_name' => 'status'],
                    ['index_name' => 'statusclaimed', 'column_name' => 'claimed'],
                ];
            }

            public function transaction(callable $work): mixed
            {
                return $work();
            }
        };
        $adapter = new MysqlSchemaBuilderAdapter($connection);

        self::assertTrue($adapter->indexExistsOnColumns('job', ['status', 'claimed']));
        self::assertFalse($adapter->indexExistsOnColumns('job', ['claimed', 'status']));
        self::assertFalse($adapter->indexExistsOnColumns('job', ['status']));
        self::assertStringContainsString('table_schema = DATABASE()', $connection->sql);
    }

    #[Test]
    public function existenceProbesAreScopedToTheCurrentSchema(): void
    {
        $connection = new class implements ConnectionInterface {
            /** @var string[] */
            public array $probes = [];

            public function execute(string $sql, array $params = []): int
            {
                return 0;
            }

            public function fetch(string $sql, array $params = []): ?array
            {
                $this->probes[] = $sql;

                return null;
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }

            public function transaction(callable $work): mixed
            {
                return $work();
            }
        };
        $adapter = new MysqlSchemaBuilderAdapter($connection);

        $adapter->tableExists('job');
        $adapter->columnExists('job', 'status');

        self::assertCount(2, $connection->probes);
        foreach ($connection->probes as $sql) {
            self::assertStringContainsString('table_schema = DATABASE()', $sql);
        }
    }

    #[Test]
    public function createTableEmitsIndexFromFieldsKey(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->createTable([
            'name' => 'demo',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'slug', 'type' => 'varchar'],
            ],
            'indexes' => [
                ['name' => 'idx_demo_slug', 'fields' => ['slug']],
            ],
        ]);

        self::assertStringContainsString('INDEX `idx_demo_slug` (`slug`)', $connection->queries[0]);
        self::assertStringContainsString('PRIMARY KEY (`id`)', $connection->queries[0]);
    }

    #[Test]
    public function createTableToleratesColumnsKeyForIndex(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->createTable([
            'name' => 'demo',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'a', 'type' => 'int'],
                ['name' => 'b', 'type' => 'int'],
            ],
            'indexes' => [
                ['name' => 'idx_demo_ab', 'fields' => ['a', 'b']],
            ],
        ]);

        self::assertStringContainsString('INDEX `idx_demo_ab` (`a`, `b`)', $connection->queries[0]);
    }

    #[Test]
    public function createTableEmitsCompositePrimaryKeyFromKeys(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->createTable([
            'name' => 'pivot',
            'columns' => [
                ['name' => 'a_id', 'type' => 'bigint', 'notnull' => true],
                ['name' => 'b_id', 'type' => 'bigint', 'notnull' => true],
            ],
            'keys' => [
                ['type' => 'primary', 'fields' => ['a_id', 'b_id']],
            ],
        ]);

        self::assertStringContainsString('PRIMARY KEY (`a_id`, `b_id`)', $connection->queries[0]);
    }

    #[Test]
    public function addIndexThrowsWhenIndexHasNoColumns(): void
    {
        $this->expectException(MiddagPersistenceException::class);
        (new MysqlSchemaBuilderAdapter($this->capturingConnection()))->addIndex('demo', ['name' => 'idx_bad']);
    }

    #[Test]
    public function nonArrayKeyEntriesAreSkippedWhenResolvingThePrimaryKey(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->createTable([
            'name' => 't',
            'columns' => [['name' => 'a', 'type' => 'int', 'notnull' => true]],
            // A malformed (non-array) keys entry must be skipped, not fatal.
            'keys' => ['garbage', ['type' => 'primary', 'fields' => ['a']]],
        ]);

        self::assertStringContainsString('PRIMARY KEY (`a`)', $connection->queries[0]);
    }

    #[Test]
    public function untypedKeyEntryIsNotEmittedAsPrimaryKey(): void
    {
        // A foreign-key-shaped entry WITHOUT an explicit type must never be
        // mis-emitted as a PRIMARY KEY (only type => 'primary' counts).
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->createTable([
            'name' => 'rel',
            'columns' => [
                ['name' => 'user_id', 'type' => 'bigint', 'notnull' => true],
                ['name' => 'role_id', 'type' => 'bigint', 'notnull' => true],
            ],
            'keys' => [
                ['name' => 'fk_user', 'fields' => ['user_id'], 'reftable' => 'users'],
            ],
        ]);

        self::assertStringNotContainsString('PRIMARY KEY', $connection->queries[0]);
    }

    #[Test]
    public function realPrimaryKeyWinsRegardlessOfKeyOrderAndForeignEntries(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->createTable([
            'name' => 'rel',
            'columns' => [
                ['name' => 'a_id', 'type' => 'bigint', 'notnull' => true],
                ['name' => 'b_id', 'type' => 'bigint', 'notnull' => true],
            ],
            'keys' => [
                ['name' => 'fk_a', 'fields' => ['a_id'], 'reftable' => 'a_table'],   // untyped FK first
                ['type' => 'primary', 'fields' => ['a_id', 'b_id']],
                ['type' => 'foreign', 'fields' => ['b_id'], 'reftable' => 'b_table'],
            ],
        ]);

        self::assertStringContainsString('PRIMARY KEY (`a_id`, `b_id`)', $connection->queries[0]);
    }

    #[Test]
    public function sequenceColumnOwnsPrimaryKeyWithoutEmittingASecondClause(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->createTable([
            'name' => 't',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'a', 'type' => 'int'],
            ],
            'keys' => [
                ['type' => 'primary', 'fields' => ['a']],
            ],
        ]);

        self::assertSame(1, substr_count($connection->queries[0], 'PRIMARY KEY'));
        self::assertStringContainsString('PRIMARY KEY (`id`)', $connection->queries[0]);
    }

    #[Test]
    public function everyStatementQuotesTheNamesWithBackticks(): void
    {
        $connection = $this->capturingConnection(['user', 'order']);
        $adapter = new MysqlSchemaBuilderAdapter($connection);

        $adapter->createTable([
            'name' => 'group',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'order', 'type' => 'int', 'default' => 1],
            ],
            'indexes' => [['name' => 'idx_order', 'fields' => ['order'], 'unique' => true]],
        ]);
        $adapter->addColumn('group', ['name' => 'user', 'type' => 'int']);
        $adapter->addIndex('group', ['name' => 'idx_user', 'fields' => ['user', 'order']]);
        $adapter->dropIndex('group', 'idx_user', ['user', 'order']);
        $adapter->dropColumn('group', 'user');
        $adapter->dropTable('group');

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `group` (', $connection->queries[0]);
        self::assertStringContainsString('`order` INT NULL', $connection->queries[0]);
        self::assertStringContainsString('PRIMARY KEY (`id`)', $connection->queries[0]);
        self::assertStringContainsString('UNIQUE INDEX `idx_order` (`order`)', $connection->queries[0]);
        self::assertSame('ALTER TABLE `group` ADD COLUMN `user` INT NULL', $connection->queries[1]);
        self::assertSame('CREATE INDEX `idx_user` ON `group` (`user`, `order`)', $connection->queries[2]);
        self::assertSame('DROP INDEX `idx_user` ON `group`', $connection->queries[3]);
        self::assertSame('ALTER TABLE `group` DROP COLUMN `user`', $connection->queries[4]);
        self::assertSame('DROP TABLE IF EXISTS `group`', $connection->queries[5]);
    }

    #[Test]
    public function dropTableEmitsIfExists(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->dropTable('demo');

        self::assertSame(['DROP TABLE IF EXISTS `demo`'], $connection->queries);
    }

    #[Test]
    public function addColumnEmitsAlterTableAddColumn(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->addColumn('demo', ['name' => 'slug', 'type' => 'varchar', 'length' => 64]);

        self::assertStringStartsWith('ALTER TABLE `demo` ADD COLUMN `slug` VARCHAR(64)', $connection->queries[0]);
    }

    #[Test]
    public function dropColumnEmitsAlterTableDropColumn(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->dropColumn('demo', 'slug');

        self::assertSame(['ALTER TABLE `demo` DROP COLUMN `slug`'], $connection->queries);
    }

    #[Test]
    public function addIndexEmitsCreateIndex(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->addIndex('demo', ['name' => 'idx_slug', 'fields' => ['slug']]);

        self::assertSame(['CREATE INDEX `idx_slug` ON `demo` (`slug`)'], $connection->queries);
    }

    #[Test]
    public function aLongIndexNameIsFittedTheSameWayOnCreateAddAndDrop(): void
    {
        $long = 'idx_' . str_repeat('very_long_', 7);
        $fitted = IndexName::fit($long, IndexName::MYSQL_MAX_BYTES);
        self::assertGreaterThan(64, strlen($long));
        self::assertLessThanOrEqual(64, strlen($fitted));

        $connection = $this->capturingConnection(['slug']);
        $adapter = new MysqlSchemaBuilderAdapter($connection);
        $adapter->createTable([
            'name' => 'demo',
            'columns' => [['name' => 'slug', 'type' => 'varchar']],
            'indexes' => [['name' => $long, 'fields' => ['slug']]],
        ]);
        $adapter->addIndex('demo', ['name' => $long, 'fields' => ['slug']]);
        $adapter->dropIndex('demo', $long, ['slug']);

        self::assertStringContainsString(sprintf('INDEX `%s` (`slug`)', $fitted), $connection->queries[0]);
        self::assertSame(sprintf('CREATE INDEX `%s` ON `demo` (`slug`)', $fitted), $connection->queries[1]);
        self::assertSame(sprintf('DROP INDEX `%s` ON `demo`', $fitted), $connection->queries[2]);
    }

    #[Test]
    public function aSixtyFourByteIndexNameIsKeptAsIs(): void
    {
        $name = str_repeat('i', 64);
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->addIndex('demo', ['name' => $name, 'fields' => ['slug']]);

        self::assertSame(sprintf('CREATE INDEX `%s` ON `demo` (`slug`)', $name), $connection->queries[0]);
    }

    #[Test]
    public function addUniqueIndexEmitsUniqueKeyword(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->addIndex('demo', ['name' => 'uq_slug', 'fields' => ['slug'], 'unique' => true]);

        self::assertSame(['CREATE UNIQUE INDEX `uq_slug` ON `demo` (`slug`)'], $connection->queries);
    }

    #[Test]
    public function mapTypeTranslatesEveryDescriptorType(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->createTable([
            'name' => 'types',
            'columns' => [
                ['name' => 'c_int', 'type' => 'int'],
                ['name' => 'c_int_len', 'type' => 'integer', 'length' => 11],
                ['name' => 'c_bigint', 'type' => 'bigint'],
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

        $sql = $connection->queries[0];
        self::assertStringContainsString('`c_int` INT ', $sql);
        self::assertStringContainsString('`c_int_len` INT(11)', $sql);
        self::assertStringContainsString('`c_bigint` BIGINT', $sql);
        self::assertStringContainsString('`c_smallint` SMALLINT', $sql);
        self::assertStringContainsString('`c_char` VARCHAR(255)', $sql);
        self::assertStringContainsString('`c_varchar` VARCHAR(64)', $sql);
        self::assertStringContainsString('`c_text` TEXT', $sql);
        self::assertStringContainsString('`c_longtext` TEXT', $sql);
        self::assertStringContainsString('`c_float` DOUBLE', $sql);
        self::assertStringContainsString('`c_number` DOUBLE', $sql);
        self::assertStringContainsString('`c_decimal` DECIMAL(10,2)', $sql);
        self::assertStringContainsString('`c_numeric` DECIMAL(8,4)', $sql);
        self::assertStringContainsString('`c_datetime` DATETIME', $sql);
        self::assertStringContainsString('`c_date` DATE', $sql);
        self::assertStringContainsString('`c_boolean` TINYINT(1)', $sql);
        self::assertStringContainsString('`c_bool` TINYINT(1)', $sql);
        self::assertStringContainsString('`c_blob` BLOB', $sql);
        self::assertStringContainsString('`c_binary` BLOB', $sql);
        self::assertStringContainsString('`c_unknown` TEXT', $sql);
        self::assertStringContainsString('`c_untyped` TEXT', $sql);
    }

    #[Test]
    public function columnDdlEmitsNotNullNumericAndStringDefaultsAndAutoIncrement(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->createTable([
            'name' => 'defaults',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true, 'default' => 99],
                ['name' => 'status', 'type' => 'int', 'notnull' => true, 'default' => 0],
                ['name' => 'label', 'type' => 'varchar', 'default' => "O'Brien"],
                ['name' => 'code', 'type' => 'varchar', 'length' => 10, 'default' => '007'],
                ['name' => 'blank', 'type' => 'varchar', 'length' => 10, 'default' => ''],
                ['name' => 'since', 'type' => 'date', 'default' => '2026-01-01'],
                ['name' => 'price', 'type' => 'decimal', 'default' => 'abc'],
            ],
        ]);

        $sql = $connection->queries[0];
        // Sequence column carries AUTO_INCREMENT and ignores its default.
        self::assertStringContainsString('`id` BIGINT NOT NULL AUTO_INCREMENT', $sql);
        self::assertStringNotContainsString('DEFAULT 99', $sql);
        // Numeric default is emitted unquoted; NOT NULL honoured.
        self::assertStringContainsString('`status` INT NOT NULL', $sql);
        self::assertStringContainsString('DEFAULT 0', $sql);
        // A string default is a hex literal: no quote or backslash to escape,
        // so the value is the same under every sql_mode.
        self::assertStringContainsString('DEFAULT _utf8mb4 0x' . bin2hex("O'Brien"), $sql);
        // Decided by the column type: a numeric-looking string stays text.
        self::assertStringContainsString('`code` VARCHAR(10) NULL  DEFAULT _utf8mb4 0x' . bin2hex('007'), $sql);
        self::assertStringContainsString("`blank` VARCHAR(10) NULL  DEFAULT ''", $sql);
        // A hex literal only on a string column: other types keep the quoted literal.
        self::assertStringContainsString("`since` DATE NULL  DEFAULT '2026-01-01'", $sql);
        self::assertStringContainsString("`price` DECIMAL(10,2) NULL  DEFAULT 'abc'", $sql);
        self::assertStringNotContainsString("O'Brien", $sql);
    }

    #[Test]
    public function tableExistsProbesInformationSchema(): void
    {
        self::assertTrue((new MysqlSchemaBuilderAdapter($this->fetchingConnection(['1' => 1])))->tableExists('demo'));
        self::assertFalse((new MysqlSchemaBuilderAdapter($this->fetchingConnection(null)))->tableExists('demo'));
    }

    #[Test]
    public function tableExistsFallsBackToProbeWhenInformationSchemaUnavailable(): void
    {
        // fetch() throws (no information_schema); the execute() probe then decides.
        $present = new class implements ConnectionInterface {
            public function execute(string $sql, array $params = []): int
            {
                return 0; // probe succeeds → table present
            }

            public function fetch(string $sql, array $params = []): ?array
            {
                throw new RuntimeException('no such table: information_schema.tables');
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }

            public function transaction(callable $work): mixed
            {
                return $work();
            }
        };
        self::assertTrue((new MysqlSchemaBuilderAdapter($present))->tableExists('demo'));

        $absent = new class implements ConnectionInterface {
            public function execute(string $sql, array $params = []): int
            {
                throw new RuntimeException('no such table: demo'); // probe fails → absent
            }

            public function fetch(string $sql, array $params = []): ?array
            {
                throw new RuntimeException('no such table: information_schema.tables');
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }

            public function transaction(callable $work): mixed
            {
                return $work();
            }
        };
        self::assertFalse((new MysqlSchemaBuilderAdapter($absent))->tableExists('demo'));
    }

    #[Test]
    public function columnExistsProbesInformationSchemaAndFailsClosed(): void
    {
        self::assertTrue((new MysqlSchemaBuilderAdapter($this->fetchingConnection(['1' => 1])))->columnExists('demo', 'slug'));

        $throwing = new class implements ConnectionInterface {
            public function execute(string $sql, array $params = []): int
            {
                return 0;
            }

            public function fetch(string $sql, array $params = []): ?array
            {
                throw new RuntimeException('no information_schema');
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }

            public function transaction(callable $work): mixed
            {
                return $work();
            }
        };
        self::assertFalse((new MysqlSchemaBuilderAdapter($throwing))->columnExists('demo', 'slug'));
    }

    #[Test]
    public function anIndexWithoutANameIsNamedAfterTheTableAndItsFields(): void
    {
        $connection = $this->capturingConnection();
        $adapter = new MysqlSchemaBuilderAdapter($connection);

        $adapter->addIndex('demo_tasks', ['name' => '', 'fields' => ['title', 'done']]);
        $adapter->addIndex('demo_tasks', ['fields' => ['done'], 'unique' => true]);
        $adapter->createTable([
            'name' => 'demo_notes',
            'columns' => [['name' => 'body', 'type' => 'text']],
            'indexes' => [['fields' => ['body']]],
        ]);

        self::assertSame('CREATE INDEX `IDX_70C0A9592B36786B102DE0AB` ON `demo_tasks` (`title`, `done`)', $connection->queries[0]);
        self::assertSame('CREATE UNIQUE INDEX `UNIQ_70C0A959102DE0AB` ON `demo_tasks` (`done`)', $connection->queries[1]);
        self::assertStringContainsString('INDEX `IDX_21836A42DBA80BB2` (`body`)', $connection->queries[2]);
    }

    #[Test]
    public function aSequenceColumnIsAlwaysNotNull(): void
    {
        $connection = $this->capturingConnection();
        (new MysqlSchemaBuilderAdapter($connection))->createTable([
            'name' => 'demo_seq',
            'columns' => [['name' => 'id', 'type' => 'bigint', 'sequence' => true]],
        ]);

        self::assertStringContainsString('`id` BIGINT NOT NULL AUTO_INCREMENT', $connection->queries[0]);
        self::assertStringNotContainsString(' NULL AUTO_INCREMENT', str_replace('NOT NULL', '', $connection->queries[0]));
    }

    /**
     * A connection whose fetch() returns a fixed row (or null), for the
     * information_schema existence probes.
     *
     * @param null|array<string, mixed> $row
     */
    private function fetchingConnection(?array $row): ConnectionInterface
    {
        return new readonly class($row) implements ConnectionInterface {
            /** @param null|array<string, mixed> $row */
            public function __construct(private ?array $row) {}

            public function execute(string $sql, array $params = []): int
            {
                return 0;
            }

            public function fetch(string $sql, array $params = []): ?array
            {
                return $this->row;
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }

            public function transaction(callable $work): mixed
            {
                return $work();
            }
        };
    }

    /**
     * @return ConnectionInterface&object{queries: string[]}
     */
    /**
     * @param list<string> $indexed the columns of the index that a query looks for
     */
    private function capturingConnection(array $indexed = []): ConnectionInterface
    {
        return new class($indexed) implements ConnectionInterface {
            /** @var string[] */
            public array $queries = [];

            /** @param list<string> $indexed */
            public function __construct(private readonly array $indexed) {}

            public function execute(string $sql, array $params = []): int
            {
                $this->queries[] = $sql;

                return 0;
            }

            public function fetch(string $sql, array $params = []): ?array
            {
                return null;
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                return array_map(static fn (string $column): array => ['column_name' => $column], $this->indexed);
            }

            public function transaction(callable $work): mixed
            {
                return $work();
            }
        };
    }
}
