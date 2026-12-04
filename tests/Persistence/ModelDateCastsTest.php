<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence;

use DateTime;
use DateTimeImmutable;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Model;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The date casts of FW-013: `datetime` and `immutable_datetime` and `date`
 * return a DateTimeImmutable (`date` at 00:00:00), `timestamp` reads and writes
 * Unix seconds as an int; each is stored in its stated form.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class ModelDateCastsTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE events (id INTEGER PRIMARY KEY AUTOINCREMENT, starts_at TEXT, starts_at_immutable TEXT, day TEXT, seen_at INTEGER)');
        Model::setConnection(new PdoConnectionAdapter($this->pdo));
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function datetimeAndImmutableDatetimeReadADateTimeImmutable(): void
    {
        $model = $this->event();
        $model->setAttribute('starts_at', '2026-03-04 05:06:07');
        $model->setAttribute('starts_at_immutable', new DateTime('2026-03-04 05:06:07'));

        foreach (['starts_at', 'starts_at_immutable'] as $key) {
            $value = $model->getAttribute($key);
            self::assertInstanceOf(DateTimeImmutable::class, $value);
            self::assertSame('2026-03-04 05:06:07', $value->format('Y-m-d H:i:s'));
        }
    }

    #[Test]
    public function dateReadsMidnightAndIsStoredAsYMd(): void
    {
        $model = $this->event();
        $model->setAttribute('day', '2026-03-04 17:45:10');

        $value = $model->getAttribute('day');
        self::assertInstanceOf(DateTimeImmutable::class, $value);
        self::assertSame('2026-03-04 00:00:00', $value->format('Y-m-d H:i:s'));

        $model->setAttribute('day', new DateTimeImmutable('2026-12-24 23:59:59'));
        $model->save();

        self::assertSame('2026-12-24', $this->pdo->query('SELECT day FROM events WHERE id = 1')->fetchColumn());
    }

    #[Test]
    public function datetimeIsStoredAsYMdHis(): void
    {
        $model = $this->event();
        $model->setAttribute('starts_at', new DateTimeImmutable('2026-01-02 03:04:05'));
        $model->setAttribute('starts_at_immutable', new DateTime('2026-06-07 08:09:10'));
        $model->save();

        $row = $this->pdo->query('SELECT starts_at, starts_at_immutable FROM events WHERE id = 1')->fetch(PDO::FETCH_NUM);
        self::assertSame(['2026-01-02 03:04:05', '2026-06-07 08:09:10'], $row);
    }

    #[Test]
    public function timestampReadsAndWritesUnixSecondsAsAnInt(): void
    {
        $model = $this->event();

        $model->setAttribute('seen_at', '1700000000');
        self::assertSame(1_700_000_000, $model->getAttribute('seen_at'));

        $model->setAttribute('seen_at', 1_700_000_001);
        self::assertSame(1_700_000_001, $model->getAttribute('seen_at'));

        $model->setAttribute('seen_at', new DateTimeImmutable('@1700000002'));
        $model->save();

        self::assertSame(1_700_000_002, (int) $this->pdo->query('SELECT seen_at FROM events WHERE id = 1')->fetchColumn());

        $loaded = $model::findOrFail(1);
        self::assertSame(1_700_000_002, $loaded->getAttribute('seen_at'));
    }

    #[Test]
    public function nullPassesThroughEveryDateCast(): void
    {
        $model = $this->event();
        foreach (['starts_at', 'starts_at_immutable', 'day', 'seen_at'] as $key) {
            $model->setAttribute($key, null);
            self::assertNull($model->getAttribute($key));
        }

        $model->save();
        self::assertNull($this->pdo->query('SELECT day FROM events WHERE id = 1')->fetchColumn());
    }

    private function event(): Model
    {
        return new class extends Model {
            protected string $table = 'events';

            /** @var array<string, string> */
            protected array $casts = [
                'starts_at' => 'datetime',
                'starts_at_immutable' => 'immutable_datetime',
                'day' => 'date',
                'seen_at' => 'timestamp',
            ];
        };
    }
}
