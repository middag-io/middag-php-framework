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
use Doctrine\DBAL\Exception\SyntaxErrorException;
use Middag\Framework\Bus\Transport\ClaimingConnection;
use Middag\Framework\Bus\Transport\ClaimingDoctrineTransport;
use Middag\Framework\Bus\Transport\DeliveryClaim;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Tests\Bus\Support\DeliveryClaimCases;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Messenger\Exception\TransportException;
use Throwable;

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

    #[Test]
    public function aFailureOfTheDatabaseIsToldWithNoTextOfTheServer(): void
    {
        $connection = $this->dbal();
        $connection->executeStatement('CREATE TABLE people (name TEXT)');
        $guarded = new ReflectionMethod(ClaimingConnection::class, 'guarded');
        $claiming = (new ReflectionClass(ClaimingConnection::class))->newInstanceWithoutConstructor();

        try {
            $guarded->invoke($claiming, static fn (): int => (int) $connection->executeStatement("DELETE FROM people WHERE name = 'ana' AND ana@example"));
            self::fail('The statement was accepted.');
        } catch (TransportException $failure) {
            self::assertInstanceOf(SyntaxErrorException::class, $failure->getPrevious());

            for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                self::assertStringNotContainsString('ana', $cause->getMessage());
            }
        }
    }

    private function dbal(): Connection
    {
        return $this->dbal ??= DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }
}
