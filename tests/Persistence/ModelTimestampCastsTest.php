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
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Model;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * With $timestamps on, the created and updated columns are date casts, as in
 * `HasAttributes::getDates()`: they read as dates and serialize as UTC ISO-8601.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class ModelTimestampCastsTest extends TestCase
{
    private string $previousZone;

    protected function setUp(): void
    {
        $this->previousZone = date_default_timezone_get();
        date_default_timezone_set('America/Sao_Paulo');

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE stamped (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, created_at TEXT, updated_at TEXT)');
        Model::setConnection(new PdoConnectionAdapter($pdo));
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
        date_default_timezone_set($this->previousZone);
    }

    #[Test]
    public function timestampsReadAsDatesAfterSaveAndFind(): void
    {
        $model = new Stamped(['name' => 'a']);
        $model->save();

        $found = Stamped::query()->find($model->getKey());

        self::assertInstanceOf(DateTimeImmutable::class, $found->getAttribute('created_at'));
        self::assertInstanceOf(DateTimeImmutable::class, $found->getAttribute('updated_at'));
    }

    #[Test]
    public function aSaveWithNothingDirtyKeepsTheUpdatedAtColumn(): void
    {
        $model = new Stamped(['name' => 'a']);
        $model->save();
        $model->resolveConnection()->execute("UPDATE stamped SET updated_at = '2000-01-01 00:00:00' WHERE id = ?", [$model->getKey()]);
        $copy = Stamped::query()->find($model->getKey());
        self::assertInstanceOf(Stamped::class, $copy);

        $copy->save();

        self::assertSame('2000-01-01 00:00:00', $copy->getAttributes()['updated_at']);
        $row = Stamped::query()->find($model->getKey());
        self::assertInstanceOf(Stamped::class, $row);
        self::assertSame('2000-01-01 00:00:00', $row->getAttributes()['updated_at']);

        $copy->name = 'b';
        $copy->save();

        $row = Stamped::query()->find($model->getKey());
        self::assertInstanceOf(Stamped::class, $row);
        self::assertNotSame('2000-01-01 00:00:00', $row->getAttributes()['updated_at'], 'a dirty save touches the timestamp');
    }

    #[Test]
    public function timestampsSerializeAsUtcIso(): void
    {
        $model = new Stamped(['name' => 'a']);
        $model->setAttribute('created_at', '2026-03-04 05:06:07');
        $model->setAttribute('updated_at', new DateTimeImmutable('2026-03-04 05:06:07'));

        // A text that names no zone is in UTC, as the database keeps it. An
        // object says its own: 05:06:07 in America/Sao_Paulo (UTC-3) is 08:06:07 UTC.
        self::assertSame('2026-03-04T05:06:07.000000Z', $model->toArray()['created_at']);
        self::assertSame('2026-03-04T08:06:07.000000Z', $model->jsonSerialize()['updated_at']);
    }

    #[Test]
    public function timestampsAreStoredAsYMdHisInUtc(): void
    {
        $model = new Stamped(['name' => 'a']);
        $model->setAttribute('created_at', new DateTimeImmutable('2026-03-04 05:06:07'));
        $model->save();

        $found = Stamped::query()->find($model->getKey());
        self::assertSame('2026-03-04 08:06:07', $found->getAttributes()['created_at']);
        self::assertSame('2026-03-04 08:06:07', $found->getAttribute('created_at')->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function withoutTimestampsTheColumnsStayPlain(): void
    {
        $model = new Plain(['name' => 'a']);
        $model->setAttribute('created_at', '2026-03-04 05:06:07');

        self::assertSame('2026-03-04 05:06:07', $model->getAttribute('created_at'));
        self::assertSame('2026-03-04 05:06:07', $model->toArray()['created_at']);
    }
}

/** @internal */
final class Stamped extends Model
{
    protected string $table = 'stamped';

    protected bool $timestamps = true;

    /** @var list<string> */
    protected array $fillable = ['name'];
}

/** @internal */
final class Plain extends Model
{
    protected string $table = 'stamped';

    /** @var list<string> */
    protected array $fillable = ['name'];
}
