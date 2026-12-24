<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Transport;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Bus\Transport\ClaimingConnection;
use Middag\Framework\Bus\Transport\ClaimingDoctrineTransport;
use Middag\Framework\Bus\Transport\DeliveryClaim;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Tests\Bus\Support\DeliveryClaimCases;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ClaimingConnection::class)]
#[CoversClass(ClaimingDoctrineTransport::class)]
#[CoversClass(DeliveryClaim::class)]
#[CoversClass(DoctrineTransportFactory::class)]
final class DeliveryClaimTest extends TestCase
{
    use DeliveryClaimCases;

    private ?Connection $dbal = null;

    protected function setUp(): void
    {
        if (!DoctrineTransportFactory::isAvailable()) {
            self::markTestSkipped((string) DoctrineTransportFactory::missingReason());
        }
    }

    protected function tearDown(): void
    {
        $this->dbal?->close();
        $this->dbal = null;
    }

    private function dbal(): Connection
    {
        return $this->dbal ??= DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }
}
