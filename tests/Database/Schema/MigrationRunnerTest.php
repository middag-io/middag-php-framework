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
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\MigrationRunner;
use Middag\Framework\Database\Schema\MysqlVersionTracker;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Database\Schema\SqliteSchemaBuilderAdapter;
use Middag\Framework\Exception\MiddagPersistenceException;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The abstract runner is exercised through a minimal concrete subclass wired to
 * the SQLite adapter + the portable version tracker over an in-memory PDO, so
 * install()/upgrade() run real DDL instead of asserting against mocks.
 *
 * @internal
 */
#[CoversClass(MigrationRunner::class)]
final class MigrationRunnerTest extends TestCase
{
    public function testInstallCreatesEveryMissingTable(): void
    {
        $connection = $this->connection();
        $adapter = new SqliteSchemaBuilderAdapter($connection);
        $builder = (new SchemaBuilder())
            ->register($this->itemsDescriptor())
            ->register($this->tagsDescriptor());

        $this->runner($builder, $adapter, $connection)->install();

        self::assertTrue($adapter->tableExists('items'));
        self::assertTrue($adapter->tableExists('tags'));
    }

    public function testInstallIsIdempotentForAlreadyPresentTables(): void
    {
        $connection = $this->connection();
        $adapter = new SqliteSchemaBuilderAdapter($connection);
        $builder = (new SchemaBuilder())->register($this->itemsDescriptor());
        $runner = $this->runner($builder, $adapter, $connection);

        $runner->install();
        // Second pass: the table already exists, so createTable() is skipped.
        $runner->install();

        self::assertTrue($adapter->tableExists('items'));
    }

    public function testUpgradeCreatesAbsentTablesAndAddsMissingColumns(): void
    {
        $connection = $this->connection();
        $adapter = new SqliteSchemaBuilderAdapter($connection);

        // Pre-create 'items' with only the id column to simulate an older schema.
        $adapter->createTable([
            'name' => 'items',
            'columns' => [['name' => 'id', 'type' => 'bigint', 'sequence' => true]],
        ]);

        // The current descriptors add a 'name' column to items and a brand-new 'tags' table.
        $builder = (new SchemaBuilder())
            ->register($this->itemsDescriptor())
            ->register($this->tagsDescriptor());

        $this->runner($builder, $adapter, $connection)->upgrade(0);

        self::assertTrue($adapter->columnExists('items', 'name'), 'missing column back-filled');
        self::assertTrue($adapter->tableExists('tags'), 'absent table created during upgrade');
    }

    public function testUpgradeAddsDescriptorIndexMissingFromAnExistingTable(): void
    {
        $connection = $this->connection();
        $adapter = new SqliteSchemaBuilderAdapter($connection);
        $adapter->createTable($this->itemsDescriptor());

        $builder = (new SchemaBuilder())->register($this->indexedItemsDescriptor());

        $this->runner($builder, $adapter, $connection)->upgrade(0);

        self::assertSame(['items_idx_items_name'], $this->indexNames($connection, 'items'));
    }

    public function testAWrongDescriptorStopsTheRunBeforeTheFirstChange(): void
    {
        foreach ([['indexes' => [['name' => 'by_name', 'columns' => ['name']]]], ['keys' => [['type' => 'primary', 'columns' => ['name']]]]] as $wrong) {
            $connection = $this->connection();
            $adapter = new SqliteSchemaBuilderAdapter($connection);
            $adapter->createTable($this->itemsDescriptor());
            $runner = $this->runner(
                (new SchemaBuilder())->register($this->tagsDescriptor())->register([...$this->itemsDescriptor(), ...$wrong]),
                $adapter,
                $connection,
            );

            foreach ([$runner->install(...), static fn () => $runner->upgrade(0)] as $run) {
                try {
                    $run();
                    self::fail('the descriptor was accepted');
                } catch (MiddagPersistenceException $exception) {
                    self::assertStringContainsString('of the table "items" uses "columns"', $exception->getMessage());
                }

                self::assertFalse($adapter->tableExists('tags'), 'the table of a good descriptor, before the wrong one');
            }
        }
    }

    public function testUpgradeIndexConvergenceIsIdempotent(): void
    {
        $connection = $this->connection();
        $adapter = new SqliteSchemaBuilderAdapter($connection);
        $adapter->createTable($this->itemsDescriptor());

        $runner = $this->runner((new SchemaBuilder())->register($this->indexedItemsDescriptor()), $adapter, $connection);

        $runner->upgrade(0);
        $runner->upgrade(0);

        self::assertCount(1, $this->indexNames($connection, 'items'));
    }

    public function testUpgradeDoesNotAddAnIndexWhoseColumnSetAlreadyHasALiveIndex(): void
    {
        $connection = $this->connection();
        $adapter = new SqliteSchemaBuilderAdapter($connection);
        $adapter->createTable($this->itemsDescriptor());
        // Same ordered column set, different name: must be left alone.
        $adapter->addIndex('items', ['name' => 'legacy_name', 'fields' => ['name']]);

        $this->runner((new SchemaBuilder())->register($this->indexedItemsDescriptor()), $adapter, $connection)->upgrade(0);

        self::assertSame(['items_legacy_name'], $this->indexNames($connection, 'items'));
    }

    public function testUpgradeMatchesIndexesOnTheOrderedColumnSet(): void
    {
        $connection = $this->connection();
        $adapter = new SqliteSchemaBuilderAdapter($connection);
        $adapter->createTable($this->itemsDescriptor());
        $adapter->addColumn('items', ['name' => 'scope', 'type' => 'varchar', 'length' => 16]);
        $adapter->addIndex('items', ['name' => 'scope_name', 'fields' => ['scope', 'name']]);

        $descriptor = $this->itemsDescriptor();
        $descriptor['columns'][] = ['name' => 'scope', 'type' => 'varchar', 'length' => 16];
        $descriptor['indexes'] = [['name' => 'name_scope', 'fields' => ['name', 'scope']]];

        $this->runner((new SchemaBuilder())->register($descriptor), $adapter, $connection)->upgrade(0);

        self::assertCount(2, $this->indexNames($connection, 'items'), 'reversed column order is a different index');
    }

    public function testUpgradeAsksTheAdapterForEachDescriptorIndexOfAnExistingTable(): void
    {
        $connection = $this->connection();
        $sqlite = new SqliteSchemaBuilderAdapter($connection);
        $sqlite->createTable($this->itemsDescriptor());

        $added = [];
        $asked = [];
        $adapter = new class($sqlite, $added, $asked) implements SchemaBuilderAdapterInterface {
            /**
             * @param list<array<string, mixed>>        $added
             * @param list<array{string, list<string>}> $asked
             */
            public function __construct(
                private readonly SqliteSchemaBuilderAdapter $inner,
                private array &$added,
                private array &$asked,
            ) {}

            public function createTable(array $descriptor): void
            {
                $this->inner->createTable($descriptor);
            }

            public function dropTable(string $tableName): void
            {
                $this->inner->dropTable($tableName);
            }

            public function addColumn(string $tableName, array $column): void
            {
                $this->inner->addColumn($tableName, $column);
            }

            public function dropColumn(string $tableName, string $columnName): void
            {
                $this->inner->dropColumn($tableName, $columnName);
            }

            public function addIndex(string $tableName, array $index): void
            {
                $this->added[] = $index;
            }

            public function dropIndex(string $tableName, string $indexName, array $fields = []): void {}

            public function tableExists(string $tableName): bool
            {
                return $this->inner->tableExists($tableName);
            }

            public function columnExists(string $tableName, string $columnName): bool
            {
                return $this->inner->columnExists($tableName, $columnName);
            }

            public function indexExistsOnColumns(string $tableName, array $columns): bool
            {
                $this->asked[] = [$tableName, $columns];

                return false;
            }
        };

        $this->runner((new SchemaBuilder())->register($this->indexedItemsDescriptor()), $adapter, $connection)->upgrade(0);

        self::assertSame([['items', ['name']]], $asked);
        self::assertSame([['name' => 'idx_items_name', 'fields' => ['name']]], $added);
    }

    public function testGetAndSetInstalledVersionDelegateToTheTracker(): void
    {
        $connection = $this->connection();
        $runner = $this->runner(new SchemaBuilder(), new SqliteSchemaBuilderAdapter($connection), $connection);

        self::assertSame(0, $runner->getInstalledVersion());

        $runner->setInstalledVersion(7);

        self::assertSame(7, $runner->getInstalledVersion());
    }

    public function testUpgradeInvokesTheOnUpgradeHookWithThePreviousVersion(): void
    {
        $connection = $this->connection();
        $adapter = new SqliteSchemaBuilderAdapter($connection);
        $tracker = new MysqlVersionTracker($connection, 'hook');

        $runner = new class(new SchemaBuilder(), $adapter, $tracker) extends MigrationRunner {
            public ?int $seenOldVersion = null;

            protected function onUpgrade(int $oldVersion): void
            {
                $this->seenOldVersion = $oldVersion;
            }
        };

        $runner->upgrade(11);

        self::assertSame(11, $runner->seenOldVersion);
    }

    /**
     * A plain concrete runner that keeps the base (no-op) onUpgrade() hook.
     */
    public function testUpgradeToRecordsTheVersionAndRunsOnce(): void
    {
        $connection = $this->connection();
        $adapter = new SqliteSchemaBuilderAdapter($connection);
        $runner = $this->countingRunner((new SchemaBuilder())->register($this->indexedItemsDescriptor()), $adapter, $connection);

        $runner->upgradeTo(7);

        self::assertTrue($adapter->tableExists('items'));
        self::assertSame(7, $runner->getInstalledVersion());
        self::assertSame([0], $runner->ran);

        $runner->upgradeTo(7);
        $runner->upgradeTo(3);
        self::assertSame([0], $runner->ran, 'This version, or a later one, is already recorded.');
        self::assertSame(7, $runner->getInstalledVersion());

        // An application that also records it writes the same value.
        $runner->setInstalledVersion(7);
        $runner->upgradeTo(8);
        self::assertSame([0, 7], $runner->ran);
        self::assertSame(8, $runner->getInstalledVersion());
    }

    public function testARunThatDiedHalfwayRecordsNothingAndTheNextOneFinishes(): void
    {
        $connection = $this->connection();
        $adapter = new SqliteSchemaBuilderAdapter($connection);
        $adapter->createTable($this->itemsDescriptor());
        $connection->execute("INSERT INTO items (name) VALUES ('kept')");
        $builder = (new SchemaBuilder())->register($this->indexedItemsDescriptor())->register($this->tagsDescriptor());
        $runner = $this->countingRunner($builder, $adapter, $connection);
        $runner->setInstalledVersion(1);
        $runner->dies = true;

        try {
            $runner->upgradeTo(2);
            self::fail('The run did not die.');
        } catch (RuntimeException) {
            self::assertTrue($adapter->tableExists('tags'), 'Part of the work was done.');
            self::assertSame(1, $runner->getInstalledVersion(), 'It is not recorded as done.');
        }

        $runner->dies = false;
        $runner->upgradeTo(2);

        self::assertSame([1, 1], $runner->ran, 'The next run starts from the version that is recorded.');
        self::assertSame(2, $runner->getInstalledVersion());
        self::assertSame(['items_idx_items_name'], $this->indexNames($connection, 'items'));
        self::assertSame([['name' => 'kept']], $connection->fetchAll('SELECT name FROM items'));
    }

    public function testInstallAndUpgradeAloneRecordNothing(): void
    {
        $connection = $this->connection();
        $runner = $this->runner((new SchemaBuilder())->register($this->itemsDescriptor()), new SqliteSchemaBuilderAdapter($connection), $connection);

        $runner->install();
        $runner->upgrade(0);

        self::assertSame(0, $runner->getInstalledVersion(), 'In a host, the host records it.');
    }

    /**
     * @return MigrationRunner&object{ran: list<int>, dies: bool}
     */
    private function countingRunner(SchemaBuilder $builder, SchemaBuilderAdapterInterface $adapter, ConnectionInterface $connection): MigrationRunner
    {
        return new class($builder, $adapter, new MysqlVersionTracker($connection, 'counting')) extends MigrationRunner {
            /** @var list<int> */
            public array $ran = [];

            public bool $dies = false;

            protected function onUpgrade(int $oldVersion): void
            {
                $this->ran[] = $oldVersion;

                if ($this->dies) {
                    throw new RuntimeException('It died here.');
                }
            }
        };
    }

    private function runner(
        SchemaBuilder $builder,
        SchemaBuilderAdapterInterface $adapter,
        ConnectionInterface $connection,
    ): MigrationRunner {
        $tracker = new MysqlVersionTracker($connection, 'runner');

        return new class($builder, $adapter, $tracker) extends MigrationRunner {};
    }

    /**
     * A fresh in-memory SQLite connection shared between adapter and tracker.
     */
    private function connection(): ConnectionInterface
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        return new PdoConnectionAdapter($pdo);
    }

    /** @return array<string, mixed> */
    private function itemsDescriptor(): array
    {
        return [
            'name' => 'items',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'name', 'type' => 'varchar', 'length' => 64],
            ],
        ];
    }

    /** @return list<string> */
    private function indexNames(ConnectionInterface $connection, string $table): array
    {
        $rows = $connection->fetchAll(
            "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL ORDER BY name",
            [$table],
        );

        return array_map(static fn (array $row): string => $row['name'], $rows);
    }

    /** @return array<string, mixed> */
    private function indexedItemsDescriptor(): array
    {
        return [...$this->itemsDescriptor(), 'indexes' => [['name' => 'idx_items_name', 'fields' => ['name']]]];
    }

    /** @return array<string, mixed> */
    private function tagsDescriptor(): array
    {
        return [
            'name' => 'tags',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
            ],
        ];
    }
}
