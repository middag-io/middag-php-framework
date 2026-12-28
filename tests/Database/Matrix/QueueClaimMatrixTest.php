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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Middag\Framework\Bus\Transport\ClaimingConnection;
use Middag\Framework\Bus\Transport\ClaimingDoctrineTransport;
use Middag\Framework\Bus\Transport\DeliveryClaim;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Tests\Bus\Support\DeliveryClaimCases;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The delivery of a `doctrine://` message is compared by the time the server
 * wrote, so it is proven on a real one (the db-matrix CI job); skipped without
 * MIDDAG_TEST_DSN.
 *
 * @internal
 */
#[CoversClass(ClaimingConnection::class)]
#[CoversClass(ClaimingDoctrineTransport::class)]
#[CoversClass(DeliveryClaim::class)]
#[CoversClass(DoctrineTransportFactory::class)]
final class QueueClaimMatrixTest extends TestCase
{
    use DeliveryClaimCases;

    private Connection $dbal;

    protected function setUp(): void
    {
        $this->dbal = MatrixConnection::dbal();
        $this->dbal->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE);
    }

    protected function tearDown(): void
    {
        if (isset($this->dbal)) {
            $this->dbal->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE);
            $this->dbal->close();
        }
    }

    /**
     * The renewal comes from a signal, so it can happen between an insert of the
     * handler and the question for its id, inside a transaction of the handler.
     */
    #[Test]
    public function aRenewalInTheMiddleOfTheWorkDoesNotTouchItAndIsSeenAtOnce(): void
    {
        $rows = self::TABLE . '_rows';
        $id = $this->dbal->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'SERIAL PRIMARY KEY' : 'INT AUTO_INCREMENT PRIMARY KEY';
        $this->dbal->executeStatement('DROP TABLE IF EXISTS ' . $rows);
        $this->dbal->executeStatement(sprintf('CREATE TABLE %s (id %s, name VARCHAR(20))', $rows, $id));
        $another = MatrixConnection::dbal();

        try {
            $worker = $this->worker();
            $envelope = $this->take($worker, send: true);
            $until = static fn (): string => (string) $another->fetchOne('SELECT delivered_at FROM ' . self::TABLE);
            $before = $until();

            $this->dbal->beginTransaction();
            $this->dbal->insert($rows, ['name' => 'a']);
            $this->dbal->insert($rows, ['name' => 'b']);
            $worker->keepalive($envelope, 7200);

            self::assertSame(2, (int) $this->dbal->lastInsertId());
            self::assertGreaterThan($before, $until(), 'the other workers see it before the commit');
            $this->dbal->rollBack();

            self::assertGreaterThan($before, $until(), 'the transaction that is undone does not take it back');
            $worker->ack($envelope);
            self::assertSame(0, $this->rows('default'));
        } finally {
            $another->close();

            if ($this->dbal->isTransactionActive()) {
                $this->dbal->rollBack();
            }

            $this->dbal->executeStatement('DROP TABLE IF EXISTS ' . $rows);
        }
    }

    private function dbal(): Connection
    {
        return $this->dbal;
    }
}
