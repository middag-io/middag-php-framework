<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Bus\Middleware\LeftTransactionMiddleware;
use Middag\Framework\Exception\MiddagPersistenceException;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

/**
 * A transaction that a handling leaves open does not reach the next one.
 *
 * @internal
 */
#[CoversClass(LeftTransactionMiddleware::class)]
final class LeftTransactionMiddlewareTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE notes (id INTEGER)');
    }

    #[Test]
    #[DataProvider('waysToBegin')]
    public function whatWasLeftOpenIsUndoneAndTheMessageFails(Closure $begin): void
    {
        try {
            $this->handle(fn () => $begin($this->connection));
            self::fail('The handling was answered as done.');
        } catch (MiddagPersistenceException $left) {
            self::assertStringContainsString('left a transaction open', $left->getMessage());
        }

        $this->assertNothingOpenAndNothingWritten();
    }

    #[Test]
    #[DataProvider('waysToBegin')]
    public function aHandlingThatThrowsKeepsItsOwnFailure(Closure $begin): void
    {
        try {
            $this->handle(function () use ($begin): never {
                $begin($this->connection);

                throw new RuntimeException('the handler failed');
            });
            self::fail('The failure was swallowed.');
        } catch (RuntimeException $failed) {
            self::assertSame('the handler failed', $failed->getPrevious()?->getMessage() ?? $failed->getMessage());
        }

        $this->assertNothingOpenAndNothingWritten();
    }

    /**
     * A statement that committed by itself, as `CREATE TABLE` on MySQL, leaves
     * nothing to roll back: the failure of the handler is still the answer.
     */
    #[Test]
    #[DataProvider('waysToBegin')]
    public function aRollbackThatFailsDoesNotHideTheFailureOfTheHandler(Closure $begin): void
    {
        try {
            $this->handle(function () use ($begin): never {
                $begin($this->connection);
                $pdo = $this->connection->getNativeConnection();
                \assert($pdo instanceof PDO);
                $pdo->exec('COMMIT');

                throw new RuntimeException('the handler failed');
            });
            self::fail('The failure was swallowed.');
        } catch (RuntimeException $failed) {
            self::assertSame('the handler failed', $failed->getPrevious()?->getMessage() ?? $failed->getMessage());
        }

        self::assertSame(0, $this->connection->getTransactionNestingLevel());
    }

    /**
     * @return iterable<string, array{Closure(Connection): void}>
     */
    public static function waysToBegin(): iterable
    {
        yield 'on DBAL' => [static function (Connection $connection): void {
            $connection->beginTransaction();
            $connection->beginTransaction();
            $connection->executeStatement('INSERT INTO notes VALUES (1)');
        }];

        yield 'on PDO' => [static function (Connection $connection): void {
            $pdo = $connection->getNativeConnection();
            \assert($pdo instanceof PDO);
            $pdo->beginTransaction();
            $pdo->exec('INSERT INTO notes VALUES (1)');
        }];
    }

    #[Test]
    public function whatCannotBeUndoneIsSaidSo(): void
    {
        $this->expectExceptionMessage('may be saved');

        $this->handle(function (): void {
            $this->connection->beginTransaction();
            $pdo = $this->connection->getNativeConnection();
            \assert($pdo instanceof PDO);
            $pdo->exec('COMMIT');
        });
    }

    #[Test]
    public function aTransactionThatWasOpenBeforeIsNotTouched(): void
    {
        $this->connection->beginTransaction();
        $this->handle(function (): void {
            $this->connection->beginTransaction();
            $this->connection->executeStatement('INSERT INTO notes VALUES (1)');
            $this->connection->commit();
        });

        self::assertSame(1, $this->connection->getTransactionNestingLevel());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notes'));
    }

    private function handle(Closure $handling): void
    {
        $handler = new readonly class($handling) implements MiddlewareInterface {
            public function __construct(private Closure $handling) {}

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                ($this->handling)();

                return $envelope;
            }
        };

        (new MessageBus([new LeftTransactionMiddleware($this->connection), $handler]))->dispatch(new stdClass());
    }

    private function assertNothingOpenAndNothingWritten(): void
    {
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        $pdo = $this->connection->getNativeConnection();
        self::assertInstanceOf(PDO::class, $pdo);
        self::assertFalse($pdo->inTransaction());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notes'));
    }
}
