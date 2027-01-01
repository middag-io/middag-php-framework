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

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Database\Matrix\MatrixConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An instant comes back the same and a day stays the same day, whatever the zone
 * of the value and of the server. On the server of the db-matrix job, or on
 * SQLite in memory.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class ModelInstantTest extends TestCase
{
    private const string TABLE = 'middag_instants';

    private string $zone;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->zone = date_default_timezone_get();
        $this->connection = MatrixConnection::dsn() !== null
            ? MatrixConnection::dbal()
            : DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new DbalSchemaBuilderAdapter($this->connection);
        $schema->dropTable(self::TABLE);
        $schema->createTable(['name' => self::TABLE, 'columns' => [
            ['name' => 'id', 'type' => 'int', 'notnull' => true, 'sequence' => true],
            ['name' => 'starts_at', 'type' => 'datetime'],
            ['name' => 'day', 'type' => 'date'],
            ['name' => 'seen_at', 'type' => 'bigint'],
            ['name' => 'created_at', 'type' => 'datetime'],
            ['name' => 'updated_at', 'type' => 'datetime'],
        ]]);
        Model::setConnection(new DbalTransactionConnectionAdapter($this->connection));
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
        Model::resetSlot();
        $this->connection->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE);
    }

    #[Test]
    #[DataProvider('serverZones')]
    public function anInstantOfAnotherZoneComesBackTheSame(string $server): void
    {
        date_default_timezone_set($server);
        $instant = new DateTimeImmutable('2026-03-04 22:30:00', new DateTimeZone('America/Sao_Paulo'));

        foreach ([$instant, $instant->format('Y-m-d\TH:i:sP'), $instant->getTimestamp()] as $value) {
            $model = $this->instant();
            $model->setAttribute('starts_at', $value);
            $model->setAttribute('seen_at', $value);
            $model->save();

            $row = $this->row($model);
            self::assertStringStartsWith('2026-03-05 01:30:00', (string) $row['starts_at'], 'It is kept in UTC.');
            self::assertSame($instant->getTimestamp(), (int) $row['seen_at']);

            $read = $model::findOrFail($model->getKey());
            self::assertInstanceOf(DateTimeImmutable::class, $read->getAttribute('starts_at'));
            self::assertSame($instant->getTimestamp(), $read->getAttribute('starts_at')->getTimestamp());
            self::assertSame('2026-03-05T01:30:00.000000Z', $read->toArray()['starts_at']);
            self::assertFalse($model->isDirty());
        }
    }

    #[Test]
    #[DataProvider('serverZones')]
    public function theSameInstantIsReadWhenTheServerChangesItsZone(string $server): void
    {
        date_default_timezone_set('Asia/Tokyo');
        $model = $this->instant();
        $model->setAttribute('starts_at', $written = new DateTimeImmutable('2026-03-04 08:00:00'));
        $model->save();

        date_default_timezone_set($server);
        self::assertSame($written->getTimestamp(), $model::findOrFail($model->getKey())->getAttribute('starts_at')->getTimestamp());
    }

    #[Test]
    #[DataProvider('serverZones')]
    public function aDayWithNoHourStaysTheSameDay(string $server): void
    {
        date_default_timezone_set($server);

        foreach (['1990-12-24', new DateTimeImmutable('1990-12-24', new DateTimeZone('Asia/Tokyo')), new DateTimeImmutable('1990-12-24 23:59:59', new DateTimeZone('America/Sao_Paulo'))] as $value) {
            $model = $this->instant();
            $model->setAttribute('day', $value);
            self::assertSame('1990-12-24T00:00:00.000000Z', $model->toArray()['day']);
            $model->save();

            self::assertSame('1990-12-24', $this->row($model)['day']);
            $read = $model::findOrFail($model->getKey());
            self::assertSame('1990-12-24 00:00:00', $read->getAttribute('day')->format('Y-m-d H:i:s'));
            self::assertSame('1990-12-24T00:00:00.000000Z', $read->toArray()['day']);
        }
    }

    #[Test]
    #[DataProvider('serverZones')]
    public function theTimesOfTheRecordAreInUtcToo(string $server): void
    {
        date_default_timezone_set($server);
        $before = time();
        $model = $this->instant();
        $model->save();

        $created = $model::findOrFail($model->getKey())->getAttribute('created_at');
        self::assertInstanceOf(DateTimeImmutable::class, $created);
        self::assertGreaterThanOrEqual($before, $created->getTimestamp());
        self::assertLessThanOrEqual(time(), $created->getTimestamp());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function serverZones(): iterable
    {
        yield 'UTC' => ['UTC'];

        yield 'behind UTC' => ['America/Sao_Paulo'];

        yield 'ahead of UTC' => ['Asia/Tokyo'];
    }

    private function instant(): Model
    {
        return new class extends Model {
            protected string $table = 'middag_instants';

            protected bool $timestamps = true;

            /** @var array<string, string> */
            protected array $casts = [
                'starts_at' => 'datetime',
                'day' => 'date',
                'seen_at' => 'timestamp',
            ];
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Model $model): array
    {
        $row = $this->connection->fetchAssociative('SELECT starts_at, day, seen_at FROM ' . self::TABLE . ' WHERE id = ?', [$model->getKey()]);
        self::assertIsArray($row);

        return $row;
    }
}
