<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Matrix;

use Closure;
use Doctrine\DBAL\ConnectionException;
use DomainException;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;
use Middag\Framework\Database\Internal\TransactionGuard;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Exception\MiddagPersistenceException;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Throwable;

/**
 * How a transaction ends on a real server when a statement inside it failed,
 * for the adapter over PDO and for the one of the standalone composition (the
 * db-matrix CI job); skipped without MIDDAG_TEST_DSN.
 *
 * @internal
 */
#[CoversClass(PdoConnectionAdapter::class)]
#[CoversClass(DbalTransactionConnectionAdapter::class)]
#[CoversClass(TransactionGuard::class)]
final class TransactionEndMatrixTest extends TestCase
{
    private PDO $observer;

    protected function setUp(): void
    {
        $this->observer = MatrixConnection::pdo();
        $this->observer->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->dropTables();
        $this->observer->exec('CREATE TABLE middag_end (id INTEGER NOT NULL PRIMARY KEY, v INTEGER NOT NULL)');
        $this->observer->exec('INSERT INTO middag_end (id, v) VALUES (1, 0), (2, 0), (3, 0)');
    }

    protected function tearDown(): void
    {
        if (isset($this->observer)) {
            $this->dropTables();
        }
    }

    /**
     * @param Closure(): ConnectionAdapterInterface $open
     */
    #[Test]
    #[DataProvider('adapters')]
    public function aRepeatedKeyThatTheWorkCaughtEndsTheTransaction(Closure $open): void
    {
        $adapter = $open();
        $caught = null;

        $thrown = $this->failureOf($adapter, static function (ConnectionAdapterInterface $c) use (&$caught): string {
            $c->execute('UPDATE middag_end SET v = 1 WHERE id = 1');

            try {
                $c->execute('INSERT INTO middag_end (id, v) VALUES (1, 5)');
            } catch (MiddagPersistenceException $middagPersistenceException) {
                $caught = $middagPersistenceException;
            }

            return 'paid';
        });

        self::assertNotNull($caught);
        self::assertSame($caught, $thrown);
        self::assertSame([0, 0, 0], $this->values());

        // The connection is as good as new.
        $adapter->transaction(static fn (ConnectionAdapterInterface $c): int => $c->execute('UPDATE middag_end SET v = 2 WHERE id = 2'));
        self::assertSame([0, 2, 0], $this->values());
    }

    /**
     * A change of table sent by another way, which MySQL commits by itself. PostgreSQL
     * does not, so there the end is asked for.
     */
    #[Test]
    public function whatTheServerSavedInTheMiddleClearsTheCache(): void
    {
        $dbal = MatrixConnection::dbal();
        $pdo = $dbal->getNativeConnection();
        self::assertInstanceOf(PDO::class, $pdo);
        $queue = new AfterCommitQueue(new NullLogger());
        $steps = [];

        $thrown = $this->failureOf(new DbalTransactionConnectionAdapter($dbal, $queue), static function (ConnectionAdapterInterface $c) use ($queue, $pdo, &$steps): void {
            $c->execute('UPDATE middag_end SET v = 1 WHERE id = 1');
            $queue->addFirst(static function () use (&$steps): void {
                $steps[] = 'clearing';
            });
            $queue->add(static function () use (&$steps): void {
                $steps[] = 'job';
            });
            $pdo->exec(MatrixConnection::driver() === 'pgsql' ? 'COMMIT' : 'ALTER TABLE middag_end ADD w INTEGER');
        });

        self::assertSame([1, 0, 0], $this->values());
        self::assertSame(['clearing'], $steps);
        self::assertStringContainsString('may have been saved', $thrown->getMessage());
    }

    /**
     * @param Closure(): ConnectionAdapterInterface $open
     */
    #[Test]
    #[DataProvider('adapters')]
    public function nothingRunsAfterTheFailure(Closure $open): void
    {
        $caught = null;
        $refused = null;

        $thrown = $this->failureOf($open(), static function (ConnectionAdapterInterface $c) use (&$caught, &$refused): void {
            try {
                $c->insert('middag_end', ['id' => 1, 'v' => 5]);
            } catch (MiddagPersistenceException $middagPersistenceException) {
                $caught = $middagPersistenceException;
            }

            try {
                $c->execute('UPDATE middag_end SET v = 1 WHERE id = 3');
            } catch (MiddagPersistenceException $middagPersistenceException) {
                $refused = $middagPersistenceException;

                throw $middagPersistenceException;
            }
        });

        self::assertInstanceOf(MiddagPersistenceException::class, $refused);
        self::assertStringStartsWith('The transaction has already failed', $refused->getMessage());
        self::assertNotNull($caught);
        self::assertSame($caught, $thrown, 'The caller gets the first failure, and not the refusal that came from it.');
        self::assertSame([0, 0, 0], $this->values());
    }

    /**
     * @param Closure(): ConnectionAdapterInterface $open
     */
    #[Test]
    #[DataProvider('adapters')]
    public function aDeadlockThatTheWorkCaughtSavesNothing(Closure $open): void
    {
        if (!\function_exists('proc_open')) {
            self::markTestSkipped('proc_open is unavailable.');
        }

        $adapter = $open();

        if (MatrixConnection::driver() === 'pgsql') {
            // Whoever waits this long is the one that is ended.
            $adapter->execute("SET deadlock_timeout = '100ms'");
        }

        $caught = null;
        $other = null;

        $thrown = $this->failureOf($adapter, function (ConnectionAdapterInterface $c) use (&$caught, &$other): void {
            $c->execute('UPDATE middag_end SET v = 1 WHERE id = 1');
            $other = $this->startTheOther();

            try {
                $c->execute('UPDATE middag_end SET v = 1 WHERE id = 2');
            } catch (MiddagPersistenceException $middagPersistenceException) {
                $caught = $middagPersistenceException;
            }

            try {
                $c->execute('UPDATE middag_end SET v = 1 WHERE id = 3');
            } catch (MiddagPersistenceException) {
            }
        });

        self::assertIsArray($other);
        self::assertSame("committed\n", fgets($other[1]), 'The other transaction won.');
        proc_close($other[0]);

        self::assertNotNull($caught, 'This transaction lost the deadlock.');
        self::assertSame($caught, $thrown);
        self::assertSame([9, 9, 0], $this->values(), 'Only the work of the other one is saved.');
    }

    /**
     * @param Closure(): ConnectionAdapterInterface $open
     */
    #[Test]
    #[DataProvider('adapters')]
    public function theFailureOfTheWorkReachesTheCallerAfterAChangeOfTable(Closure $open): void
    {
        $refused = null;
        $failure = new DomainException('the work failed');

        $thrown = $this->failureOf($open(), static function (ConnectionAdapterInterface $c) use (&$refused, $failure): never {
            $c->execute('UPDATE middag_end SET v = 1 WHERE id = 1');

            try {
                $c->execute("/* a comment */\n CREATE TABLE middag_end_new (id INTEGER)");
            } catch (MiddagPersistenceException $middagPersistenceException) {
                $refused = $middagPersistenceException;
            }

            throw $failure;
        });

        self::assertSame($failure, $thrown);
        self::assertSame([0, 0, 0], $this->values());
        self::assertSame(MatrixConnection::driver() === 'mysql', $refused instanceof MiddagPersistenceException, 'Only MySQL and MariaDB commit by themselves.');
    }

    /**
     * @param Closure(): ConnectionAdapterInterface $open
     */
    #[Test]
    #[DataProvider('adapters')]
    public function aTemporaryTableIsAccepted(Closure $open): void
    {
        $open()->transaction(static function (ConnectionAdapterInterface $c): void {
            $c->execute('CREATE TEMPORARY TABLE middag_end_temporary (id INTEGER)');
            $c->execute('UPDATE middag_end SET v = 1 WHERE id = 1');
        });

        self::assertSame([1, 0, 0], $this->values());
    }

    #[Test]
    public function aTransactionThatTheServerEndedIsNotReportedAsDone(): void
    {
        $pdo = MatrixConnection::pdo();
        $dbal = MatrixConnection::dbal();

        foreach ([[new PdoConnectionAdapter($pdo), $pdo], [new DbalTransactionConnectionAdapter($dbal), $dbal->getNativeConnection()]] as [$adapter, $native]) {
            self::assertInstanceOf(PDO::class, $native);
            $thrown = $this->failureOf($adapter, static function (ConnectionAdapterInterface $c) use ($native): void {
                $c->execute('UPDATE middag_end SET v = 1 WHERE id = 1');
                $native->exec('ROLLBACK');
            });

            self::assertInstanceOf(MiddagPersistenceException::class, $thrown);
            self::assertStringContainsString('ended the transaction', $thrown->getMessage());
            self::assertSame([0, 0, 0], $this->values());
        }
    }

    /**
     * @param Closure(): ConnectionAdapterInterface $open
     */
    #[Test]
    #[DataProvider('adapters')]
    public function aStatementThatEndsTheTransactionIsRefused(Closure $open): void
    {
        $adapter = $open();

        foreach (['COMMIT AND CHAIN', 'START TRANSACTION', 'BEGIN', 'COMMIT', 'ROLLBACK'] as $sql) {
            $thrown = $this->failureOf($adapter, static function (ConnectionAdapterInterface $c) use ($sql): void {
                $c->execute('UPDATE middag_end SET v = 1 WHERE id = 1');
                $c->execute($sql);
            });

            self::assertStringContainsString('begins or ends a transaction', $thrown->getMessage(), $sql);
            self::assertSame([0, 0, 0], $this->values(), $sql);
        }
    }

    #[Test]
    public function aDeadlockInsideATransactionOfDbalLeavesTheConnectionUsable(): void
    {
        $dbal = MatrixConnection::dbal();
        $adapter = new DbalTransactionConnectionAdapter($dbal);

        if (MatrixConnection::driver() === 'pgsql') {
            $adapter->execute("SET deadlock_timeout = '100ms'");
        }

        $other = null;
        $this->failureOf($adapter, function (ConnectionAdapterInterface $c) use ($dbal, &$other): void {
            $c->execute('UPDATE middag_end SET v = 1 WHERE id = 1');
            $other = $this->startTheOther();
            $dbal->beginTransaction();

            // As a queue does: its own rollback fails when the server has ended everything.
            try {
                $dbal->executeStatement('UPDATE middag_end SET v = 1 WHERE id = 2');
            } finally {
                $dbal->rollBack();
            }
        });

        self::assertIsArray($other);
        self::assertSame("committed\n", fgets($other[1]), 'The other transaction won.');
        proc_close($other[0]);

        self::assertSame(0, $dbal->getTransactionNestingLevel());
        $adapter->transaction(static fn (ConnectionAdapterInterface $c): int => $c->execute('UPDATE middag_end SET v = 2 WHERE id = 3'));
        self::assertSame([9, 9, 2], $this->values());
    }

    #[Test]
    public function aTransactionOfDbalThatTheWorkLeftOpenIsNotReportedAsSaved(): void
    {
        $dbal = MatrixConnection::dbal();
        $adapter = new DbalTransactionConnectionAdapter($dbal);
        $leavesOpen = static function (ConnectionAdapterInterface $c) use ($dbal): string {
            $c->execute('UPDATE middag_end SET v = 1 WHERE id = 1');
            $dbal->beginTransaction();

            return 'paid';
        };

        $this->failureOf($adapter, $leavesOpen);
        self::assertSame(0, $dbal->getTransactionNestingLevel());
        self::assertSame([0, 0, 0], $this->values());

        $this->failureOf($adapter, function (ConnectionAdapterInterface $c) use ($leavesOpen): void {
            $c->execute('UPDATE middag_end SET v = 1 WHERE id = 3');
            $this->failureOf($c, $leavesOpen);
        });
        self::assertSame(0, $dbal->getTransactionNestingLevel());
        self::assertSame([0, 0, 0], $this->values());
    }

    #[Test]
    public function aFailureOutsideTheAdapterIsSeenBeforeTheCommit(): void
    {
        $dbal = MatrixConnection::dbal();
        $adapter = new DbalTransactionConnectionAdapter($dbal);
        $returned = true;

        try {
            $adapter->transaction(static function (ConnectionAdapterInterface $c) use ($dbal): void {
                $c->execute('UPDATE middag_end SET v = 1 WHERE id = 1');

                try {
                    $dbal->executeStatement('INSERT INTO middag_end (id, v) VALUES (1, 5)');
                } catch (Throwable) {
                }
            });
        } catch (MiddagPersistenceException) {
            $returned = false;
        }

        // MySQL goes on after a repeated key, and PostgreSQL undoes everything.
        self::assertSame(MatrixConnection::driver() === 'mysql', $returned);
        self::assertSame([$returned ? 1 : 0, 0, 0], $this->values());
    }

    #[Test]
    public function aNestedTransactionThatFailedEndsTheWholeOne(): void
    {
        $adapter = new DbalTransactionConnectionAdapter(MatrixConnection::dbal());
        $received = null;

        $thrown = $this->failureOf($adapter, function (ConnectionAdapterInterface $c) use (&$received): void {
            $c->execute('UPDATE middag_end SET v = 1 WHERE id = 1');
            $received = $this->failureOf($c, static function (ConnectionAdapterInterface $c): void {
                $c->execute('UPDATE middag_end SET v = 1 WHERE id = 2');
                $c->execute('INSERT INTO middag_end (id, v) VALUES (1, 5)');
            });

            $c->execute('UPDATE middag_end SET v = 1 WHERE id = 3');
        });

        self::assertInstanceOf(MiddagDuplicateRecordException::class, $thrown);
        self::assertSame($received, $thrown);
        self::assertSame([0, 0, 0], $this->values());

        $adapter->transaction(static fn (ConnectionAdapterInterface $c): int => $c->execute('UPDATE middag_end SET v = 2 WHERE id = 2'));
        self::assertSame([0, 2, 0], $this->values());
    }

    /**
     * @param Closure(): ConnectionAdapterInterface $open
     */
    #[Test]
    #[DataProvider('adapters')]
    public function aRepeatedKeyThatTheStatementAcceptsIsNotAFailure(Closure $open): void
    {
        $open()->transaction(static function (ConnectionAdapterInterface $c): void {
            $c->execute('UPDATE middag_end SET v = 1 WHERE id = 1');
            $c->execute('INSERT INTO middag_end (id, v) VALUES (2, 9)' . $c->dialect()->upsertClause(['id'], []));
            $c->execute('UPDATE middag_end SET v = 1 WHERE id = 3');
        });

        self::assertSame([1, 0, 1], $this->values());
    }

    /**
     * @return iterable<string, array{Closure(): ConnectionAdapterInterface}>
     */
    public static function adapters(): iterable
    {
        yield 'over PDO' => [static fn (): ConnectionAdapterInterface => new PdoConnectionAdapter(MatrixConnection::pdo())];

        yield 'standalone composition' => [static fn (): ConnectionAdapterInterface => new DbalTransactionConnectionAdapter(MatrixConnection::dbal())];
    }

    #[Test]
    public function aFailureInsideATransactionOfTheApplicationRefusesItsCommit(): void
    {
        $dbal = MatrixConnection::dbal();
        $adapter = new DbalTransactionConnectionAdapter($dbal);

        $dbal->beginTransaction();
        $dbal->executeStatement('UPDATE middag_end SET v = 1 WHERE id = 1');
        $this->failureOf($adapter, static fn (ConnectionAdapterInterface $c): int => $c->insert('middag_end', ['id' => 1, 'v' => 5]));

        try {
            $dbal->commit();
            self::fail('The commit was accepted.');
        } catch (ConnectionException) {
            $dbal->rollBack();
        }

        self::assertSame([0, 0, 0], $this->values());
    }

    #[Test]
    public function aNestedTransactionThatTheServerEndedTakesTheOuterOneWithIt(): void
    {
        $dbal = MatrixConnection::dbal();
        $adapter = new DbalTransactionConnectionAdapter($dbal);

        $thrown = $this->failureOf($adapter, function (ConnectionAdapterInterface $c) use ($dbal): void {
            $c->execute('UPDATE middag_end SET v = 1 WHERE id = 1');
            $this->failureOf($c, static fn (): int|string => $dbal->executeStatement('ROLLBACK'));

            try {
                $c->execute('UPDATE middag_end SET v = 1 WHERE id = 3');
            } catch (MiddagPersistenceException) {
            }
        });

        self::assertInstanceOf(MiddagPersistenceException::class, $thrown);
        self::assertSame([0, 0, 0], $this->values());

        $adapter->transaction(static fn (ConnectionAdapterInterface $c): int => $c->execute('UPDATE middag_end SET v = 2 WHERE id = 2'));
        self::assertSame([0, 2, 0], $this->values());
    }

    private function failureOf(ConnectionAdapterInterface $adapter, callable $work): Throwable
    {
        try {
            $adapter->transaction($work);
        } catch (Throwable $throwable) {
            return $throwable;
        }

        self::fail('transaction() returned as if it had saved.');
    }

    /**
     * Another process that holds row 2, waits for row 1 and has more to undo,
     * so MySQL ends the transaction of the test.
     *
     * @return array{resource, resource}
     */
    private function startTheOther(): array
    {
        $code = <<<'PHP'
            $pdo = new PDO(getenv('MIDDAG_TEST_DSN'), getenv('MIDDAG_TEST_USER') ?: null, getenv('MIDDAG_TEST_PASSWORD') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') { $pdo->exec("SET deadlock_timeout = '30s'"); }
            $pdo->beginTransaction();
            for ($i = 10; $i < 40; $i++) { $pdo->exec("INSERT INTO middag_end (id, v) VALUES ($i, 9)"); }
            $pdo->exec('UPDATE middag_end SET v = 9 WHERE id = 2');
            echo "ready\n";
            $pdo->exec('UPDATE middag_end SET v = 9 WHERE id = 1');
            $pdo->commit();
            echo "committed\n";
            PHP;

        $process = proc_open([\PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("ready\n", fgets($pipes[1]), 'The other transaction started.');
        // Time for it to wait for row 1.
        usleep(300_000);

        return [$process, $pipes[1]];
    }

    /**
     * @return list<int>
     */
    private function values(): array
    {
        $rows = $this->observer->query('SELECT v FROM middag_end WHERE id < 4 ORDER BY id');
        self::assertNotFalse($rows);

        return array_map(intval(...), $rows->fetchAll(PDO::FETCH_COLUMN));
    }

    private function dropTables(): void
    {
        $this->observer->exec('DROP TABLE IF EXISTS middag_end');
        $this->observer->exec('DROP TABLE IF EXISTS middag_end_new');
    }
}
