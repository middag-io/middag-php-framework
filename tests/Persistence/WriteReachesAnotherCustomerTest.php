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

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;
use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Tests\Database\Matrix\MatrixConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * A write by id never reaches a row that is of another customer.
 *
 * @internal
 */
final class WriteReachesAnotherCustomerTest extends TestCase
{
    private DbalTransactionConnectionAdapter $db;

    private string $generatedKey;

    protected function setUp(): void
    {
        Model::resetSlot();
        // The server of the database matrix when it names one, else SQLite.
        $dbal = null === MatrixConnection::dsn() ? DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]) : MatrixConnection::dbal();
        $dbal->executeStatement('DROP TABLE IF EXISTS notes');
        $dbal->executeStatement('DROP TABLE IF EXISTS memos');
        $this->db = new DbalTransactionConnectionAdapter($dbal, new AfterCommitQueue(new NullLogger()));
        $platform = $dbal->getDatabasePlatform();
        $this->generatedKey = match (true) {
            $platform instanceof SQLitePlatform => 'INTEGER PRIMARY KEY',
            $platform instanceof PostgreSQLPlatform => 'SERIAL PRIMARY KEY',
            default => 'INT AUTO_INCREMENT PRIMARY KEY',
        };
        $this->db->execute('CREATE TABLE notes (id ' . $this->generatedKey . ', tenant_id INT, active INT, body VARCHAR(20))');
        $this->db->execute("INSERT INTO notes (tenant_id, active, body) VALUES (1, 1, 'before')");
        Model::setConnection($this->db);
        CustomerNote::$tenant = 1;
        ActiveCustomerNote::$tenant = 1;
        CustomerNote::addGlobalScope('customer', static fn (ModelQuery $q): ModelQuery => $q->where('tenant_id', CustomerNote::$tenant));
        ActiveCustomerNote::addGlobalScope('customer', static fn (ModelQuery $q): ModelQuery => $q->where('tenant_id', ActiveCustomerNote::$tenant)->where('active', 1));
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function controlReadUnderOneAndSavedUnderAnother(): void
    {
        $this->assertRefused(CustomerNote::find(1), 'save');
    }

    #[Test]
    public function oneScopeOfCustomerAndActiveAfterTheRowWasArchived(): void
    {
        $note = ActiveCustomerNote::find(1);
        $this->db->execute('UPDATE notes SET active = 0 WHERE id = 1');

        $this->assertRefused($note, 'save');
    }

    #[Test]
    public function theRowMovedToAThirdCustomerMeanwhile(): void
    {
        $note = CustomerNote::find(1);
        $this->db->execute('UPDATE notes SET tenant_id = 3 WHERE id = 1');

        $this->assertRefused($note, 'save');
    }

    #[Test]
    public function theRowMovedToAnotherCustomerWhileTheSameOneHoldsTheObject(): void
    {
        foreach (['save', 'delete'] as $write) {
            $this->db->execute('UPDATE notes SET tenant_id = 1 WHERE id = 1');
            $note = CustomerNote::find(1);
            $this->db->execute('UPDATE notes SET tenant_id = 3 WHERE id = 1');
            $note->body = 'after';

            try {
                $note->{$write}();
                self::fail($write . ' was not refused');
            } catch (MiddagNotFoundException) {
                self::assertSame('before', $this->db->fetch('SELECT body FROM notes WHERE id = 1')['body']);
            }
        }
    }

    /**
     * What the person wrote would be lost, and the answer would say that it was saved.
     */
    #[Test]
    public function aRowThatIsGoneIsNotSaved(): void
    {
        $filtered = CustomerNote::find(1);
        $free = CustomerNote::query()->withoutGlobalScopes()->find(1);
        self::assertInstanceOf(CustomerNote::class, $free);
        $this->db->execute('DELETE FROM notes WHERE id = 1');

        foreach ([$filtered, $free] as $note) {
            $note->body = 'after';

            try {
                $note->save();
                self::fail('A row that is gone was saved.');
            } catch (MiddagNotFoundException) {
                self::assertSame('after', $note->body);
            }
        }
    }

    #[Test]
    public function aSaveThatWritesTheValueThatIsAlreadyThereIsASave(): void
    {
        $note = CustomerNote::query()->withoutGlobalScopes()->find(1);
        $this->db->execute("UPDATE notes SET body = 'after' WHERE id = 1");
        $note->body = 'after';

        self::assertTrue($note->save(), 'MySQL counts no row here');
    }

    #[Test]
    public function theSameCustomerArchivesAndSavesAgain(): void
    {
        $note = ActiveCustomerNote::find(1);
        $note->active = 0;
        self::assertTrue($note->save());
        $note->body = 'after';
        self::assertTrue($note->save());
        self::assertTrue($note->delete());
    }

    #[Test]
    #[DataProvider('customersThatReadAsTheSameNumber')]
    public function customersThatReadAsTheSameNumberAreTwo(string $one, string $other): void
    {
        $this->memoOf($one);
        $memo = Memo::find(1);
        Memo::$owner = $other;
        $memo->body = 'after';

        try {
            $memo->save();
            self::fail('The write was not refused.');
        } catch (MiddagNotFoundException) {
            self::assertSame('before', $this->db->fetch('SELECT body FROM memos WHERE id = 1')['body']);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function customersThatReadAsTheSameNumber(): iterable
    {
        yield 'two zeros with an exponent' => ['0e12', '0e34'];

        yield 'a number written two ways' => ['100', '1e2'];

        yield 'a leading zero' => ['1', '01'];
    }

    #[Test]
    public function aCustomerGivenAsTextIsTheSameAsTheNumber(): void
    {
        $this->memoOf('42');
        Memo::$owner = 42;
        $memo = Memo::find(1);
        Memo::$owner = '42';
        $memo->body = 'after';

        self::assertTrue($memo->save());
        self::assertTrue($memo->delete());
    }

    #[Test]
    public function theRowMovedBetweenTheCheckAndTheWrite(): void
    {
        foreach (['save', 'delete'] as $write) {
            $this->db->execute('DROP TABLE IF EXISTS memos');
            $this->memoOf('1');
            $memo = Memo::find(1);
            $memo->body = 'after';
            // The third query of the write is the write itself.
            Memo::$beforeQuery = [3, fn (): int => $this->db->execute("UPDATE memos SET owner = '3'")];

            try {
                $memo->{$write}();
                self::fail($write . ' was not refused');
            } catch (MiddagNotFoundException) {
                self::assertSame('before', $this->db->fetch('SELECT body FROM memos WHERE id = 1')['body']);
            }
        }
    }

    #[Test]
    public function aWriteThatChangesNothingInTheRowIsNotARefusal(): void
    {
        $this->memoOf('1');
        $memo = Memo::find(1);
        $memo->body = 'other';
        $this->db->execute("UPDATE memos SET body = 'other'");

        self::assertTrue($memo->save());
    }

    #[Test]
    public function createdUnderOneAndSavedUnderAnother(): void
    {
        $this->assertRefused(CustomerNote::create(['tenant_id' => 1, 'active' => 1, 'body' => 'before']), 'save');
    }

    #[Test]
    public function createdUnderOneAndDeletedUnderAnother(): void
    {
        $this->assertRefused(CustomerNote::create(['tenant_id' => 1, 'active' => 1, 'body' => 'before']), 'delete');
    }

    #[Test]
    public function serializedAndSavedUnderAnother(): void
    {
        $this->assertRefused(unserialize(serialize(CustomerNote::find(1))), 'save');
    }

    #[Test]
    public function aModelThatKnowsNothingOfItsRowAsksForEveryScope(): void
    {
        $this->memoOf('1');
        $memo = (new Memo())->newFromBuilder(['id' => 1, 'owner' => '1', 'body' => 'before']);
        $memo->body = 'after';

        self::assertTrue($memo->save());
        Memo::$owner = '2';
        $memo->body = 'other';
        $this->expectException(MiddagNotFoundException::class);
        $memo->save();
    }

    #[Test]
    public function aScopeThatCannotSayAtTheInsertIsAskedAtTheWrite(): void
    {
        $this->memoOf('1');
        $fails = true;
        Memo::addGlobalScope('now', static function (ModelQuery $q) use (&$fails): ModelQuery {
            if ($fails) {
                throw new RuntimeException('not yet');
            }

            return $q->where(static fn ($group) => $group->where('owner', Memo::$owner)->orWhere('owner', 'shared'));
        });
        $memo = new Memo(['owner' => '1', 'body' => 'before']);
        self::assertTrue($memo->save());
        $fails = false;
        $memo->body = 'after';

        self::assertTrue($memo->save());
    }

    private function memoOf(string $owner): void
    {
        $this->db->execute('CREATE TABLE memos (id ' . $this->generatedKey . ', owner VARCHAR(10), body VARCHAR(20))');
        $this->db->execute("INSERT INTO memos (owner, body) VALUES ('" . $owner . "', 'before')");
        Memo::$owner = $owner;
        Memo::$beforeQuery = null;
        Memo::addGlobalScope('owner', static fn (ModelQuery $q): ModelQuery => $q->where('owner', Memo::$owner));
    }

    private function assertRefused(Model $note, string $write): void
    {
        CustomerNote::$tenant = 2;
        ActiveCustomerNote::$tenant = 2;
        $id = $note->getKey();
        $note->body = 'after';
        $refused = false;

        try {
            $note->{$write}();
        } catch (MiddagNotFoundException) {
            $refused = true;
        }

        $body = $this->db->fetch('SELECT body FROM notes WHERE id = ' . (int) $id)['body'] ?? 'gone';
        self::assertSame(['refused', 'before'], [$refused ? 'refused' : 'written', $body]);
    }
}

/** @internal */
class CustomerNote extends Model
{
    public static int $tenant = 1;

    protected string $table = 'notes';

    protected bool $timestamps = false;

    protected array $guarded = [];
}

/** @internal */
class ActiveCustomerNote extends Model
{
    public static int $tenant = 1;

    protected string $table = 'notes';

    protected bool $timestamps = false;

    protected array $guarded = [];
}

/** @internal */
class Memo extends Model
{
    public static int|string $owner = '';

    /** @var null|array{int, callable} runs before the query of that order */
    public static ?array $beforeQuery = null;

    protected string $table = 'memos';

    protected array $fillable = ['owner', 'body'];

    public function newModelQuery(): ModelQuery
    {
        if (null !== self::$beforeQuery && 0 === --self::$beforeQuery[0]) {
            (self::$beforeQuery[1])();
        }

        return parent::newModelQuery();
    }
}
