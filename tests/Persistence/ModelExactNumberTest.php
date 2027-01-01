<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Persistence\Internal\ExactNumber;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Database\Matrix\MatrixConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An exact number comes back with every cent, as text. On the server of the
 * db-matrix job, or on SQLite in memory.
 *
 * @internal
 */
#[CoversClass(ExactNumber::class)]
#[CoversClass(Model::class)]
final class ModelExactNumberTest extends TestCase
{
    private const string TABLE = 'middag_prices';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = MatrixConnection::dsn() !== null
            ? MatrixConnection::dbal()
            : DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new DbalSchemaBuilderAdapter($this->connection);
        $schema->dropTable(self::TABLE);
        $schema->createTable(['name' => self::TABLE, 'columns' => [
            ['name' => 'id', 'type' => 'int', 'notnull' => true, 'sequence' => true],
            ['name' => 'price', 'type' => 'decimal', 'length' => 15, 'decimals' => 2],
        ]]);
        Model::setConnection(new DbalTransactionConnectionAdapter($this->connection));
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
        $this->connection->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE);
    }

    #[Test]
    #[DataProvider('prices')]
    public function thePriceComesBackWithItsCents(float|int|string $given, string $expected): void
    {
        $price = PriceRecord::create(['price' => $given]);
        $this->assertSame($expected, $price->getAttribute('price'));

        $read = PriceRecord::query()->find($price->getAttribute('id'));
        $this->assertInstanceOf(PriceRecord::class, $read);
        $this->assertSame($expected, $read->getAttribute('price'));
        $this->assertSame($expected, $read->toArray()['price']);

        $read->setAttribute('price', $given);
        $this->assertFalse($read->isDirty(), 'The same amount written another way changes nothing.');
    }

    /**
     * @return iterable<string, array{float|int|string, string}>
     */
    public static function prices(): iterable
    {
        yield 'text' => ['10.40', '10.40'];

        yield 'float' => [10.4, '10.40'];

        yield 'integer' => [10, '10.00'];

        yield 'fifteen digits' => ['1234567890123.45', '1234567890123.45'];

        yield 'negative' => ['-0.05', '-0.05'];

        yield 'zero has no sign' => ['-0.001', '0.00'];

        yield 'a half goes away from zero' => ['1.005', '1.01'];

        yield 'also when negative' => ['-1.005', '-1.01'];

        yield 'nines' => ['9.999', '10.00'];

        yield 'sum of floats' => [0.1 + 0.2, '0.30'];
    }

    #[Test]
    #[DataProvider('texts')]
    public function theDigitsAreKeptWithNoFloat(mixed $given, int $places, string $expected): void
    {
        $precision = ini_set('precision', '4');

        try {
            $this->assertSame($expected, ExactNumber::of($given, $places));
        } finally {
            ini_set('precision', (string) $precision);
        }
    }

    /**
     * @return iterable<string, array{mixed, int, string}>
     */
    public static function texts(): iterable
    {
        yield 'more digits than a float has' => ['12345678901234567890.123456789', 9, '12345678901234567890.123456789'];

        yield 'no places' => ['2.5', 0, '3'];

        yield 'only the fraction' => ['.5', 2, '0.50'];

        yield 'zeros and sign in front' => ['+007.1', 2, '7.10'];

        yield 'exponent' => ['1.5e3', 2, '1500.00'];

        yield 'large float' => [1.0E+25, 0, '10000000000000000905969664'];

        yield 'small float' => [1.0E-7, 2, '0.00'];

        yield 'the ini does not round it' => [1234.56, 2, '1234.56'];
    }

    #[Test]
    #[DataProvider('notNumbers')]
    public function whatIsNotANumberIsRefused(mixed $given): void
    {
        $this->expectException(InvalidArgumentException::class);

        ExactNumber::of($given, 2);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function notNumbers(): iterable
    {
        yield 'text' => ['ten'];

        yield 'comma' => ['10,40'];

        yield 'empty' => [''];

        yield 'only a point' => ['.'];

        yield 'two points' => ['1.0.0'];

        yield 'infinite' => [INF];

        yield 'not a number' => [NAN];

        yield 'boolean' => [true];
    }
}

/**
 * @internal
 */
final class PriceRecord extends Model
{
    protected string $table = 'middag_prices';

    protected array $guarded = [];

    protected array $casts = ['price' => 'decimal:2'];
}
