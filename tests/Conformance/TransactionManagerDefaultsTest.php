<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Database\Conformance\TransactionManagerConformanceTestCase;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;
use Middag\Framework\Database\Internal\DbalTransactionManager;
use Middag\Framework\Tests\Database\Matrix\MatrixConnection;
use Middag\Framework\Tests\Fixture\HostQueue\ArrayLogger;

/**
 * The transaction manager kit run against the one of the standalone
 * composition, on the server of the db-matrix job, or on SQLite in memory.
 *
 * @internal
 */
final class TransactionManagerDefaultsTest extends TransactionManagerConformanceTestCase
{
    private ?Connection $connection = null;

    private DbalTransactionConnectionAdapter $adapter;

    private ArrayLogger $logger;

    protected function tearDown(): void
    {
        $this->connection?->executeStatement('DROP TABLE IF EXISTS middag_after');
    }

    protected function createManager(): TransactionManagerInterface
    {
        $this->connection = MatrixConnection::dsn() !== null
            ? MatrixConnection::dbal()
            : DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('DROP TABLE IF EXISTS middag_after');
        $this->connection->executeStatement('CREATE TABLE middag_after (id INTEGER NOT NULL PRIMARY KEY, name VARCHAR(50) NOT NULL)');

        $this->logger = new ArrayLogger();
        $queue = new AfterCommitQueue($this->logger);
        $this->adapter = new DbalTransactionConnectionAdapter($this->connection, $queue);

        return new DbalTransactionManager($this->connection, $this->adapter, $queue);
    }

    protected function save(string $name): void
    {
        $this->adapter->execute('INSERT INTO middag_after (id, name) SELECT COUNT(*) + 1, ? FROM middag_after', [$name]);
    }

    protected function saved(): array
    {
        return array_map(static fn (array $row): string => (string) $row['name'], $this->adapter->fetchAll('SELECT name FROM middag_after ORDER BY id'));
    }

    protected function loggedFailures(): int
    {
        return count($this->logger->messages());
    }

    protected function inATransactionOfTheConnection(callable $operation): void
    {
        $this->adapter->transaction($operation);
    }

    protected function openATransactionOutside(): Closure
    {
        $connection = $this->connection;
        self::assertInstanceOf(Connection::class, $connection);
        $connection->beginTransaction();

        return static fn () => $connection->commit();
    }
}
