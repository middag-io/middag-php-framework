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

use Closure;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\DescriptorFields;
use Middag\Framework\Database\Schema\MysqlSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\SqliteSchemaBuilderAdapter;
use Middag\Framework\Exception\MiddagPersistenceException;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An index and a key name their columns in `fields`. `columns` is refused by
 * every adapter, before any table changes.
 *
 * @internal
 */
#[CoversClass(DescriptorFields::class)]
final class DescriptorFieldsTest extends TestCase
{
    private const array TABLE = [
        'name' => 'orders',
        'columns' => [
            ['name' => 'number', 'type' => 'int', 'notnull' => true],
            ['name' => 'shop', 'type' => 'int', 'notnull' => true],
        ],
    ];

    /**
     * @param Closure(PDO): SchemaBuilderAdapterInterface $adapter
     */
    #[Test]
    #[DataProvider('adapters')]
    public function columnsIsRefusedInAnIndexAndInAKeyBeforeTheTableExists(Closure $adapter): void
    {
        $adapter = $adapter($this->pdo());

        foreach ([
            'The index "by_shop" of the table "orders" uses "columns", which nothing reads. Write "fields".' => ['indexes' => [['name' => 'by_shop', 'columns' => ['shop']]]],
            'The key "(unnamed)" of the table "orders" uses "columns", which nothing reads. Write "fields".' => ['keys' => [['type' => 'primary', 'columns' => ['shop', 'number']]]],
        ] as $message => $part) {
            self::assertSame($message, $this->refusal(static fn () => $adapter->createTable([...self::TABLE, ...$part])));
            self::assertFalse($adapter->tableExists('orders'));
        }
    }

    /**
     * @param Closure(PDO): SchemaBuilderAdapterInterface $adapter
     */
    #[Test]
    #[DataProvider('adapters')]
    public function columnsIsRefusedInAnIndexAddedLater(Closure $adapter): void
    {
        $adapter = $adapter($this->pdo());
        $adapter->createTable(self::TABLE);

        self::assertStringContainsString('uses "columns"', $this->refusal(static fn () => $adapter->addIndex('orders', ['name' => 'by_shop', 'columns' => ['shop']])));
    }

    /**
     * @return iterable<string, array{Closure(PDO): SchemaBuilderAdapterInterface}>
     */
    public static function adapters(): iterable
    {
        yield 'MySQL' => [static fn (PDO $pdo): SchemaBuilderAdapterInterface => new MysqlSchemaBuilderAdapter(new PdoConnectionAdapter($pdo))];

        yield 'SQLite' => [static fn (PDO $pdo): SchemaBuilderAdapterInterface => new SqliteSchemaBuilderAdapter(new PdoConnectionAdapter($pdo))];

        yield 'DBAL' => [static fn (): SchemaBuilderAdapterInterface => new DbalSchemaBuilderAdapter(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]))];
    }

    #[Test]
    public function columnsBesideFieldsIsRefusedToo(): void
    {
        self::assertStringContainsString('uses "columns"', $this->refusal(static fn (): array => DescriptorFields::ofIndex(['fields' => ['shop'], 'columns' => ['number']], 'orders')));
    }

    #[Test]
    public function anIndexWithNoColumnIsRefused(): void
    {
        self::assertSame(
            'The index "by_shop" of the table "orders" must name at least one column, in "fields".',
            $this->refusal(static fn (): array => DescriptorFields::ofIndex(['name' => 'by_shop'], 'orders')),
        );
    }

    #[Test]
    public function onlyAKeyTypedPrimaryIsThePrimaryKey(): void
    {
        self::assertSame(['shop', 'number'], DescriptorFields::ofPrimaryKey(['keys' => [
            ['fields' => ['number']],
            ['type' => 'foreign', 'fields' => ['shop']],
            ['type' => 'primary', 'fields' => ['shop', 'number']],
        ]]));
        self::assertSame([], DescriptorFields::ofPrimaryKey(['keys' => [['type' => 'foreign', 'fields' => ['shop']]]]));
        self::assertSame([], DescriptorFields::ofPrimaryKey([]));
    }

    private function pdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    /**
     * @param Closure(): mixed $work
     */
    private function refusal(Closure $work): string
    {
        try {
            $work();
        } catch (MiddagPersistenceException $exception) {
            return $exception->getMessage();
        }

        self::fail('nothing was refused');
    }
}
