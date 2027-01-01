<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;
use Middag\Framework\Database\Internal\FailureReportingMiddleware;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * A failure caught on the DBAL connection itself, and not through the adapter,
 * ends the transaction of the library too.
 *
 * @internal
 */
#[CoversClass(FailureReportingMiddleware::class)]
#[CoversClass(DbalTransactionConnectionAdapter::class)]
final class DbalDirectFailureTest extends TestCase
{
    private Connection $connection;

    private DbalTransactionConnectionAdapter $adapter;

    protected function setUp(): void
    {
        $configuration = (new Configuration())->setMiddlewares([new FailureReportingMiddleware()]);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $this->connection->executeStatement('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
        $this->connection->executeStatement('INSERT INTO notes VALUES (1)');
        $this->adapter = new DbalTransactionConnectionAdapter($this->connection);
    }

    #[Test]
    #[DataProvider('failures')]
    public function itsTransactionDoesNotCommit(Closure $statement): void
    {
        try {
            $this->adapter->transaction(function () use ($statement): void {
                $this->adapter->execute('INSERT INTO notes VALUES (2)');

                try {
                    $statement($this->connection);
                } catch (Throwable) {
                }
            });
            self::fail('The transaction was answered as committed.');
        } catch (Throwable $failure) {
            self::assertStringContainsString('SQLSTATE', $failure->getMessage());
        }

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notes'));
    }

    /**
     * @return iterable<string, array{Closure(Connection): mixed}>
     */
    public static function failures(): iterable
    {
        yield 'exec' => [static fn (Connection $c): int|string => $c->executeStatement('INSERT INTO notes VALUES (1)')];

        yield 'prepared' => [static fn (Connection $c): int|string => $c->executeStatement('INSERT INTO notes VALUES (?)', [1])];

        yield 'query' => [static fn (Connection $c): mixed => $c->fetchOne('SELECT nothing FROM notes')];
    }

    /**
     * Symfony reads this answer to create the table of a queue and send again.
     */
    #[Test]
    public function aTableThatDoesNotExistLeavesTheTransactionAsItWas(): void
    {
        $this->adapter->transaction(function (): void {
            $this->adapter->execute('INSERT INTO notes VALUES (2)');

            try {
                $this->connection->executeStatement('INSERT INTO later VALUES (1)');
            } catch (Throwable) {
            }
        });

        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notes'));
    }

    #[Test]
    public function withNoTransactionOfTheLibraryNothingIsKept(): void
    {
        try {
            $this->connection->executeStatement('INSERT INTO notes VALUES (1)');
        } catch (Throwable) {
        }

        self::assertSame(2, $this->adapter->transaction(fn (): int => $this->adapter->execute('INSERT INTO notes VALUES (2)') + 1));
    }
}
