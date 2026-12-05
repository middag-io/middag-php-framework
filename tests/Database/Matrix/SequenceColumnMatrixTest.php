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

use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\IndexName;
use Middag\Framework\Database\Schema\MysqlSchemaBuilderAdapter;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The MySQL schema adapter against a real MySQL or MariaDB: a sequence column
 * declared without `notnull` is still created (the engine refuses NULL on an
 * AUTO_INCREMENT column, error 1171), and an unnamed index gets a usable name.
 * Skipped without MIDDAG_TEST_DSN, and on engines other than MySQL.
 *
 * @internal
 */
#[CoversNothing]
final class SequenceColumnMatrixTest extends TestCase
{
    private const string TABLE = 'middag_matrix_sequence';

    private PdoConnectionAdapter $connection;

    private MysqlSchemaBuilderAdapter $ddl;

    protected function setUp(): void
    {
        if (MatrixConnection::driver() !== 'mysql') {
            self::markTestSkipped('The MySQL schema adapter targets MySQL and MariaDB only.');
        }

        $this->connection = new PdoConnectionAdapter(MatrixConnection::pdo());
        $this->ddl = new MysqlSchemaBuilderAdapter($this->connection);
        $this->ddl->dropTable(self::TABLE);
    }

    protected function tearDown(): void
    {
        if (MatrixConnection::dsn() !== null && MatrixConnection::driver() === 'mysql') {
            $this->ddl->dropTable(self::TABLE);
        }
    }

    #[Test]
    public function aSequenceColumnWithoutNotNullIsCreated(): void
    {
        $this->ddl->createTable([
            'name' => self::TABLE,
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'title', 'type' => 'varchar', 'length' => 40],
            ],
        ]);

        self::assertTrue($this->ddl->tableExists(self::TABLE));
        self::assertGreaterThan(0, $this->connection->insert(self::TABLE, ['title' => 'a']));
    }

    #[Test]
    public function anIndexWithoutANameIsCreatedUnderTheGeneratedName(): void
    {
        $this->ddl->createTable([
            'name' => self::TABLE,
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'title', 'type' => 'varchar', 'length' => 40],
                ['name' => 'note', 'type' => 'varchar', 'length' => 40],
            ],
            'indexes' => [['fields' => ['title']]],
        ]);
        $this->ddl->addIndex(self::TABLE, ['name' => '', 'fields' => ['note']]);

        self::assertTrue($this->ddl->indexExistsOnColumns(self::TABLE, ['title']));
        self::assertTrue($this->ddl->indexExistsOnColumns(self::TABLE, ['note']));

        $names = $this->connection->fetchAll(
            'SELECT DISTINCT INDEX_NAME AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME <> ?',
            [self::TABLE, 'PRIMARY'],
        );
        $found = array_map(static fn (array|object $r): string => (string) (((array) $r)['n'] ?? ((array) $r)['INDEX_NAME']), $names);
        sort($found);
        $expected = [
            IndexName::generated(self::TABLE, ['note'], false, IndexName::POSTGRESQL_MAX_BYTES),
            IndexName::generated(self::TABLE, ['title'], false, IndexName::POSTGRESQL_MAX_BYTES),
        ];
        sort($expected);
        self::assertSame($expected, $found);
    }

    #[Test]
    public function aStringDefaultOnALatin1ColumnIsStoredAsTheSameText(): void
    {
        $this->connection->execute(sprintf('CREATE TABLE `%s` (`id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY) DEFAULT CHARSET=latin1', self::TABLE));
        $this->ddl->addColumn(self::TABLE, ['name' => 'label', 'type' => 'varchar', 'length' => 40, 'default' => "caf\u{e9} O'Brien"]);
        $this->ddl->addColumn(self::TABLE, ['name' => 'blank', 'type' => 'varchar', 'length' => 20, 'default' => '']);

        $this->connection->execute(sprintf('INSERT INTO `%s` (`id`) VALUES (NULL)', self::TABLE));
        $row = $this->connection->fetch(sprintf('SELECT CONVERT(`label` USING utf8mb4) AS label, `blank` FROM `%s`', self::TABLE));

        self::assertSame(['label' => "caf\u{e9} O'Brien", 'blank' => ''], $row);
    }

    #[Test]
    public function aNumericLookingDefaultOnAStringColumnKeepsItsLeadingZeros(): void
    {
        $this->ddl->createTable([
            'name' => self::TABLE,
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'code', 'type' => 'varchar', 'length' => 10, 'default' => '007'],
                ['name' => 'qty', 'type' => 'int', 'default' => '5'],
            ],
        ]);

        $this->connection->execute(sprintf('INSERT INTO `%s` (`id`) VALUES (NULL)', self::TABLE));
        $row = $this->connection->fetch(sprintf('SELECT `code`, `qty` FROM `%s`', self::TABLE));

        self::assertSame('007', (string) $row['code']);
        self::assertSame(5, (int) $row['qty']);
    }

    #[Test]
    #[DataProvider('sqlModes')]
    public function aStringDefaultKeepsItsExactValueUnderEverySqlMode(string $extraMode): void
    {
        $this->connection->execute('SET SESSION sql_mode = ' . ($extraMode === '' ? '@@GLOBAL.sql_mode' : "CONCAT(@@GLOBAL.sql_mode, ',{$extraMode}')"));
        $value = "O'Brien \\n back\\slash \"quoted\" caf\u{e9}";

        try {
            $this->ddl->createTable([
                'name' => self::TABLE,
                'columns' => [
                    ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                    ['name' => 'label', 'type' => 'varchar', 'length' => 80, 'default' => $value],
                    ['name' => 'blank', 'type' => 'varchar', 'length' => 20, 'default' => ''],
                ],
            ]);

            $this->connection->execute(sprintf('INSERT INTO `%s` (`id`) VALUES (NULL)', self::TABLE));
            $row = $this->connection->fetch(sprintf('SELECT `label`, `blank` FROM `%s`', self::TABLE));
        } finally {
            $this->connection->execute('SET SESSION sql_mode = @@GLOBAL.sql_mode');
        }

        self::assertSame(['label' => $value, 'blank' => ''], $row);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sqlModes(): iterable
    {
        yield 'default sql_mode' => [''];

        yield 'NO_BACKSLASH_ESCAPES' => ['NO_BACKSLASH_ESCAPES'];
    }
}
