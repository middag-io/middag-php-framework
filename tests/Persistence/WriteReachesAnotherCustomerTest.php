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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * F-14: a write by id under customer 2 never reaches a row that is not of customer 2.
 *
 * @internal
 */
final class WriteReachesAnotherCustomerTest extends TestCase
{
    private DbalTransactionConnectionAdapter $db;

    protected function setUp(): void
    {
        Model::resetSlot();
        // The server of the database matrix when it names one, else SQLite.
        $dbal = null === MatrixConnection::dsn() ? DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]) : MatrixConnection::dbal();
        $dbal->executeStatement('DROP TABLE IF EXISTS notes');
        $this->db = new DbalTransactionConnectionAdapter($dbal, new AfterCommitQueue(new NullLogger()));
        $platform = $dbal->getDatabasePlatform();
        $id = match (true) {
            $platform instanceof SQLitePlatform => 'INTEGER PRIMARY KEY',
            $platform instanceof PostgreSQLPlatform => 'SERIAL PRIMARY KEY',
            default => 'INT AUTO_INCREMENT PRIMARY KEY',
        };
        $this->db->execute('CREATE TABLE notes (id ' . $id . ', tenant_id INT, active INT, body VARCHAR(20))');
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
