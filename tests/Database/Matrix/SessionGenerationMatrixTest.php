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

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\SchemaAttributeReader;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\Framework\Http\Session\DatabaseSessionGenerationStore;
use Middag\Framework\Tests\Http\Support\SessionGenerationStoreCases;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The generation of the sessions of a person on a real server (the db-matrix
 * CI job); skipped without MIDDAG_TEST_DSN.
 *
 * @internal
 */
#[CoversClass(DatabaseSessionGenerationStore::class)]
final class SessionGenerationMatrixTest extends TestCase
{
    use SessionGenerationStoreCases;

    protected function setUp(): void
    {
        MatrixConnection::requireDsn();

        $schema = new DbalSchemaBuilderAdapter(MatrixConnection::dbal());
        $schema->dropTable(DatabaseSessionGenerationStore::TABLE);
        $schema->createTable((new SchemaAttributeReader())->read(DatabaseSessionGenerationStore::class));
    }

    protected function tearDown(): void
    {
        if (null !== MatrixConnection::dsn()) {
            (new DbalSchemaBuilderAdapter(MatrixConnection::dbal()))->dropTable(DatabaseSessionGenerationStore::TABLE);
        }
    }

    #[Test]
    public function aTransactionThatReadAnOldNumberTakesALaterOneOrThrows(): void
    {
        $connection = $this->connection();
        $store = new DatabaseSessionGenerationStore($connection);
        $elsewhere = new DatabaseSessionGenerationStore($this->otherConnection());
        $elsewhere->advance(7);

        try {
            $mine = $connection->transaction(static function () use ($store, $elsewhere): int {
                // MySQL keeps answering this number inside the transaction.
                self::assertSame(1, $store->current(7));
                self::assertSame(2, $elsewhere->advance(7));
                self::assertSame(3, $elsewhere->advance(7));

                return $store->advance(7);
            });
        } catch (MiddagPersistenceException) {
            // MariaDB refuses a write over a row that changed since the
            // transaction read it (innodb_snapshot_isolation). The others have
            // to find the number.
            self::assertStringContainsString('MariaDB', (string) MatrixConnection::pdo()->getAttribute(PDO::ATTR_SERVER_VERSION));
            self::assertSame(3, $elsewhere->current(7), 'the call that threw advanced nothing');

            return;
        }

        self::assertSame(4, $mine);
        self::assertSame(4, $elsewhere->current(7));
    }

    private function connection(): ConnectionAdapterInterface
    {
        return new PdoConnectionAdapter(MatrixConnection::pdo());
    }

    private function otherConnection(): ConnectionAdapterInterface
    {
        return $this->connection();
    }
}
