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
use Middag\Framework\Bus\Transport\ClaimingConnection;
use Middag\Framework\Bus\Transport\ClaimingDoctrineTransport;
use Middag\Framework\Bus\Transport\DeliveryClaim;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Tests\Bus\Support\DeliveryClaimCases;
use PHPUnit\Framework\Attributes\CoversClass;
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

    private function dbal(): Connection
    {
        return $this->dbal;
    }
}
