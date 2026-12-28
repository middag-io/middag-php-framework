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

use Middag\Framework\Database\Contract\VersionTrackerInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\MigrationRunner;
use Middag\Framework\Database\Schema\MysqlVersionTracker;
use Middag\Framework\Database\Schema\SchemaBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Install and the additive, forward-only upgrade against a real server through
 * the DBAL schema adapter (the standalone path for MySQL, MariaDB and
 * PostgreSQL, FW-017). Skipped without MIDDAG_TEST_DSN.
 *
 * @internal
 */
final class SchemaMatrixTest extends TestCase
{
    private const string TABLE = 'middag_matrix_widget';

    private DbalSchemaBuilderAdapter $adapter;

    protected function setUp(): void
    {
        MatrixConnection::requireDsn();

        $this->adapter = new DbalSchemaBuilderAdapter(MatrixConnection::dbal());
        $this->adapter->dropTable(self::TABLE);
    }

    protected function tearDown(): void
    {
        if (MatrixConnection::dsn() !== null) {
            $this->adapter->dropTable(self::TABLE);
        }
    }

    #[Test]
    public function installCreatesTheTableAndIsIdempotent(): void
    {
        $runner = $this->runner($this->descriptor(withNote: false));

        $runner->install();
        $runner->install();

        self::assertTrue($this->adapter->tableExists(self::TABLE));
        self::assertTrue($this->adapter->columnExists(self::TABLE, 'title'));
        self::assertTrue($this->adapter->indexExistsOnColumns(self::TABLE, ['title']));
    }

    #[Test]
    public function upgradeAddsAMissingColumnAndIndexAndKeepsEverythingElse(): void
    {
        $this->runner($this->descriptor(withNote: false))->install();

        $runner = $this->runner($this->descriptor(withNote: true));
        $runner->upgrade(1);
        $runner->upgrade(1);

        self::assertTrue($this->adapter->columnExists(self::TABLE, 'note'));
        self::assertTrue($this->adapter->columnExists(self::TABLE, 'title'));
        self::assertTrue($this->adapter->indexExistsOnColumns(self::TABLE, ['note']));
        self::assertTrue($this->adapter->indexExistsOnColumns(self::TABLE, ['title']));
    }

    #[Test]
    public function aColumnRemovedFromTheDescriptorIsNeverDropped(): void
    {
        $this->runner($this->descriptor(withNote: true))->install();

        $this->runner($this->descriptor(withNote: false))->upgrade(1);

        self::assertTrue($this->adapter->columnExists(self::TABLE, 'note'), 'upgrade() is forward-only');
    }

    #[Test]
    public function theVersionIsTrackedByTheRunner(): void
    {
        $runner = $this->runner($this->descriptor(withNote: false));

        self::assertSame(0, $runner->getInstalledVersion());
        $runner->setInstalledVersion(3);
        self::assertSame(3, $runner->getInstalledVersion());
    }

    #[Test]
    public function upgradeToRecordsTheVersionInTheTableOfTheLibrary(): void
    {
        $connection = new PdoConnectionAdapter(MatrixConnection::pdo());
        $make = fn (bool $withNote): MigrationRunner => new class((new SchemaBuilder())->register($this->descriptor($withNote)), $this->adapter, new MysqlVersionTracker($connection, 'matrix')) extends MigrationRunner {};

        try {
            $make(false)->upgradeTo(1);
            self::assertSame(1, $make(false)->getInstalledVersion());

            $make(true)->upgradeTo(2);
            self::assertSame(2, $make(true)->getInstalledVersion());
        } finally {
            $connection->execute("DELETE FROM _middag_schema_versions WHERE lib_key = 'matrix'");
        }
    }

    /**
     * @param array<string, mixed> $descriptor
     */
    private function runner(array $descriptor): MigrationRunner
    {
        $tracker = new class implements VersionTrackerInterface {
            private int $version = 0;

            public function getVersion(): int
            {
                return $this->version;
            }

            public function setVersion(int $version): void
            {
                $this->version = $version;
            }
        };

        return new class((new SchemaBuilder())->register($descriptor), $this->adapter, $tracker) extends MigrationRunner {};
    }

    /**
     * @return array<string, mixed>
     */
    private function descriptor(bool $withNote): array
    {
        $columns = [
            ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
            ['name' => 'title', 'type' => 'varchar', 'length' => 120, 'notnull' => true],
        ];
        $indexes = [['name' => 'idx_widget_title', 'fields' => ['title']]];

        if ($withNote) {
            $columns[] = ['name' => 'note', 'type' => 'varchar', 'length' => 120];
            $indexes[] = ['name' => 'idx_widget_note', 'fields' => ['note']];
        }

        return ['name' => self::TABLE, 'columns' => $columns, 'indexes' => $indexes];
    }
}
