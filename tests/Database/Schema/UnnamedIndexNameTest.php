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

use Doctrine\DBAL\DriverManager;
use Middag\Framework\Database\Contract\ConnectionInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\MysqlSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\SqliteSchemaBuilderAdapter;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * One descriptor, one index name: an index declared without a name is named
 * the same by the DBAL adapter and by the native MySQL and SQLite adapters,
 * so a schema does not depend on which adapter built it.
 *
 * @internal
 */
final class UnnamedIndexNameTest extends TestCase
{
    private const array COLUMNS = [
        ['name' => 'id', 'type' => 'int', 'sequence' => true],
        ['name' => 'status', 'type' => 'int'],
    ];

    private const array INDEXES = [['fields' => ['status']], ['fields' => ['id', 'status'], 'unique' => true]];

    #[Test]
    public function theNativeAdaptersNameAnUnnamedIndexAsTheDbalAdapterDoes(): void
    {
        $dbal = $this->dbalNames();

        self::assertSame(['IDX_A8936DC57B00651C', 'UNIQ_A8936DC5BF3967507B00651C'], array_map('strtoupper', $dbal));
        self::assertSame($dbal, $this->sqliteNames());
        self::assertSame($dbal, $this->mysqlNames());
    }

    #[Test]
    public function anUnnamedIndexIsDroppedByTheNameItGot(): void
    {
        $dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        foreach ([new DbalSchemaBuilderAdapter($dbal), new SqliteSchemaBuilderAdapter(new PdoConnectionAdapter($pdo))] as $adapter) {
            $adapter->createTable(['name' => 'jobs', 'columns' => self::COLUMNS, 'indexes' => self::INDEXES]);
            self::assertTrue($adapter->indexExistsOnColumns('jobs', ['status']));

            $adapter->dropIndex('jobs', 'IDX_A8936DC57B00651C', ['status']);

            self::assertFalse($adapter->indexExistsOnColumns('jobs', ['status']));
            self::assertTrue($adapter->indexExistsOnColumns('jobs', ['id', 'status']));
        }
    }

    /**
     * @return list<string>
     */
    private function dbalNames(): array
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $adapter = new DbalSchemaBuilderAdapter($connection);
        $adapter->createTable(['name' => 'jobs', 'columns' => self::COLUMNS, 'indexes' => self::INDEXES]);

        $names = [];
        foreach ($connection->createSchemaManager()->introspectTable('jobs')->getIndexes() as $index) {
            if (!$index->isPrimary()) {
                $names[] = $index->getObjectName()->toString();
            }
        }
        sort($names);

        // DBAL folds the case of an unquoted name; the engine stored it as given.
        return array_map(static fn (string $name): string => strtoupper($name), $names);
    }

    /**
     * @return list<string>
     */
    private function sqliteNames(): array
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $adapter = new SqliteSchemaBuilderAdapter(new PdoConnectionAdapter($pdo));
        $adapter->createTable(['name' => 'jobs', 'columns' => self::COLUMNS]);
        foreach (self::INDEXES as $index) {
            $adapter->addIndex('jobs', $index);
        }

        $names = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'jobs' AND name NOT LIKE 'sqlite_%'")?->fetchAll(PDO::FETCH_COLUMN);
        sort($names);

        return array_values($names);
    }

    /**
     * @return list<string>
     */
    private function mysqlNames(): array
    {
        $connection = new class implements ConnectionInterface {
            /** @var list<string> */
            public array $queries = [];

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
                return [];
            }

            public function transaction(callable $work): mixed
            {
                return $work($this);
            }
        };

        $adapter = new MysqlSchemaBuilderAdapter($connection);
        foreach (self::INDEXES as $index) {
            $adapter->addIndex('jobs', $index);
        }

        $names = [];
        foreach ($connection->queries as $sql) {
            self::assertSame(1, preg_match('/INDEX `([^`]+)` ON/', $sql, $match));
            $names[] = $match[1];
        }
        sort($names);

        return $names;
    }
}
