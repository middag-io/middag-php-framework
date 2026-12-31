<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\ConnectionException;
use Doctrine\DBAL\DriverManager;
use DomainException;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;
use Middag\Framework\Database\Internal\DbalTransactionManager;
use Middag\Framework\Database\Internal\TransactionGuard;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\Framework\Tests\Database\Support\CommitWithNoAnswer;
use Middag\Framework\Tests\Fixture\HostQueue\ArrayLogger;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Throwable;

/**
 * The first failed statement ends the transaction, on in-memory SQLite. What
 * only a server does, such as a deadlock, is in
 * {@see Matrix\TransactionEndMatrixTest}.
 *
 * @internal
 */
#[CoversClass(PdoConnectionAdapter::class)]
#[CoversClass(DbalTransactionConnectionAdapter::class)]
#[CoversClass(TransactionGuard::class)]
final class TransactionFailureTest extends TestCase
{
    /**
     * @param Closure(ConnectionAdapterInterface): mixed $statement
     */
    #[Test]
    #[DataProvider('failures')]
    public function aCaughtFailureOfAnyStatementEndsTheTransaction(Closure $statement): void
    {
        foreach (self::adapters() as $name => [$adapter]) {
            $this->fill($adapter);
            $caught = null;
            $refused = null;

            $thrown = $this->failureOf($adapter, static function (ConnectionAdapterInterface $c) use ($statement, &$caught, &$refused): void {
                $c->execute('UPDATE t SET v = 1 WHERE id = 1');

                try {
                    $statement($c);
                } catch (MiddagPersistenceException $middagPersistenceException) {
                    $caught = $middagPersistenceException;
                }

                try {
                    $c->execute('UPDATE t SET v = 1 WHERE id = 2');
                } catch (MiddagPersistenceException $middagPersistenceException) {
                    $refused = $middagPersistenceException;
                }
            });

            self::assertNotNull($caught, $name);
            self::assertSame($caught, $thrown, $name);
            self::assertSame($caught, $refused?->getPrevious(), $name);
            self::assertSame([0, 0], $this->values($adapter), $name);
        }
    }

    /**
     * @return iterable<string, array{Closure(ConnectionAdapterInterface): mixed}>
     */
    public static function failures(): iterable
    {
        yield 'execute' => [static fn (ConnectionAdapterInterface $c): int => $c->execute('INSERT INTO t (id, v) VALUES (1, 5)')];

        yield 'fetch' => [static fn (ConnectionAdapterInterface $c): ?array => $c->fetch('SELECT nothing FROM t')];

        yield 'fetchAll' => [static fn (ConnectionAdapterInterface $c): array => $c->fetchAll('SELECT nothing FROM t')];

        yield 'cursor' => [static fn (ConnectionAdapterInterface $c): iterable => $c->cursor('SELECT nothing FROM t')];

        yield 'insert' => [static fn (ConnectionAdapterInterface $c): int => $c->insert('t', ['id' => 1, 'v' => 5])];

        yield 'update' => [static function (ConnectionAdapterInterface $c): void {
            $c->update('t', ['id' => 1, 'nothing' => 5]);
        }];

        yield 'delete' => [static function (ConnectionAdapterInterface $c): void {
            $c->delete('missing', ['id' => 5]);
        }];

        yield 'find' => [static fn (ConnectionAdapterInterface $c): ?array => $c->find('missing', ['id' => 5])];

        yield 'findAll' => [static fn (ConnectionAdapterInterface $c): array => $c->findAll('missing', ['id' => 5])];
    }

    #[Test]
    #[DataProvider('adapters')]
    public function everyStatementRunsAndCommitsWhenNoneFails(ConnectionAdapterInterface $adapter): void
    {
        $this->fill($adapter);

        $read = $adapter->transaction(static function (ConnectionAdapterInterface $c): array {
            $c->insert('t', ['id' => 3, 'v' => 3]);
            $c->update('t', ['id' => 1, 'v' => 1]);
            $c->delete('t', ['id' => 2]);

            return [
                $c->fetch('SELECT v FROM t WHERE id = 1'),
                $c->find('t', ['id' => 3]),
                count($c->findAll('t')),
                iterator_to_array($c->cursor('SELECT v FROM t ORDER BY id'), false),
            ];
        });

        self::assertSame([['v' => 1], ['id' => 3, 'v' => 3], 2, [['v' => 1], ['v' => 3]]], $read);
        self::assertSame([1, 3], $this->values($adapter));
    }

    #[Test]
    #[DataProvider('adapters')]
    public function aRefusalBeforeTheDatabaseUndoesNothing(ConnectionAdapterInterface $adapter): void
    {
        $this->fill($adapter);

        $adapter->transaction(static function (ConnectionAdapterInterface $c): void {
            $c->execute('UPDATE t SET v = 1 WHERE id = 1');

            try {
                $c->insert('t', []);
            } catch (MiddagPersistenceException) {
            }
        });

        self::assertSame([1, 0], $this->values($adapter));
    }

    #[Test]
    #[DataProvider('adapters')]
    public function aNestedTransactionThatFailedEndsTheWholeOne(ConnectionAdapterInterface $adapter): void
    {
        $this->fill($adapter);
        $received = null;

        $thrown = $this->failureOf($adapter, function (ConnectionAdapterInterface $c) use (&$received): void {
            $c->execute('UPDATE t SET v = 1 WHERE id = 1');
            $received = $this->failureOf($c, static function (ConnectionAdapterInterface $c): void {
                try {
                    $c->execute('INSERT INTO t (id, v) VALUES (1, 5)');
                } catch (MiddagPersistenceException) {
                }
            });

            $c->execute('UPDATE t SET v = 1 WHERE id = 2');
        });

        self::assertInstanceOf(MiddagDuplicateRecordException::class, $thrown);
        self::assertSame($received, $thrown);
        self::assertSame([0, 0], $this->values($adapter));

        $adapter->transaction(static fn (ConnectionAdapterInterface $c): int => $c->execute('UPDATE t SET v = 2 WHERE id = 2'));
        self::assertSame([0, 2], $this->values($adapter));
    }

    #[Test]
    #[DataProvider('adapters')]
    public function anExceptionOfTheNestedWorkEndsTheWholeOne(ConnectionAdapterInterface $adapter): void
    {
        $this->fill($adapter);
        $own = new DomainException('The receipt is already there.');

        $thrown = $this->failureOf($adapter, function (ConnectionAdapterInterface $c) use ($own): void {
            $c->execute('UPDATE t SET v = 1 WHERE id = 1');
            self::assertSame($own, $this->failureOf($c, static fn (): never => throw $own));
        });

        self::assertSame($own, $thrown);
        self::assertSame([0, 0], $this->values($adapter));
    }

    #[Test]
    #[DataProvider('adapters')]
    public function aNestedTransactionCommitsWithTheOuterOne(ConnectionAdapterInterface $adapter): void
    {
        $this->fill($adapter);

        $answer = $adapter->transaction(static function (ConnectionAdapterInterface $c): string {
            $c->execute('UPDATE t SET v = 1 WHERE id = 1');
            $inner = $c->transaction(static function (ConnectionAdapterInterface $c): string {
                $c->execute('UPDATE t SET v = 2 WHERE id = 2');

                return 'saved';
            });
            $c->execute('UPDATE t SET v = v + 1 WHERE id = 1');

            return $inner;
        });

        self::assertSame('saved', $answer);
        self::assertSame([2, 2], $this->values($adapter));
    }

    #[Test]
    public function aTransactionBegunByHandOnThePdoIsRefused(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $adapter = new PdoConnectionAdapter($pdo);
        $this->fill($adapter);
        $pdo->beginTransaction();

        $refused = $this->failureOf($adapter, static fn (ConnectionAdapterInterface $c): int => $c->execute('UPDATE t SET v = 1 WHERE id = 1'));

        self::assertSame('SQL begin failed.', $refused->getMessage());
        $pdo->rollBack();
        self::assertSame([0, 0], $this->values($adapter));
    }

    #[Test]
    #[DataProvider('adapters')]
    public function aRepeatedKeyThatTheStatementAcceptsIsNotAFailure(ConnectionAdapterInterface $adapter): void
    {
        $this->fill($adapter);

        $adapter->transaction(static function (ConnectionAdapterInterface $c): void {
            $c->execute('UPDATE t SET v = 1 WHERE id = 1');
            $c->execute('INSERT INTO t (id, v) VALUES (2, 9)' . $c->dialect()->upsertClause(['id'], []));
            $c->execute('INSERT INTO t (id, v) VALUES (2, 7)' . $c->dialect()->upsertClause(['id'], ['v']));
            $c->insert('t', ['id' => 3, 'v' => 3]);
        });

        self::assertSame([1, 7, 3], $this->values($adapter));
    }

    #[Test]
    #[DataProvider('adapters')]
    public function anExceptionThatTheWorkThrowsByItselfReachesTheCaller(ConnectionAdapterInterface $adapter): void
    {
        $this->fill($adapter);
        $own = new DomainException('The receipt is already there.');

        $thrown = $this->failureOf($adapter, static function (ConnectionAdapterInterface $c) use ($own): void {
            try {
                $c->insert('t', ['id' => 1, 'v' => 5]);
            } catch (MiddagPersistenceException) {
                throw $own;
            }
        });

        self::assertSame($own, $thrown);
        self::assertSame([0, 0], $this->values($adapter));
    }

    #[Test]
    public function aFailureInsideATransactionOfTheApplicationRefusesItsCommit(): void
    {
        $dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $adapter = new DbalTransactionConnectionAdapter($dbal);
        $this->fill($adapter);

        $dbal->beginTransaction();
        $adapter->execute('UPDATE t SET v = 1 WHERE id = 1');
        $this->failureOf($adapter, static fn (ConnectionAdapterInterface $c): int => $c->insert('t', ['id' => 1, 'v' => 5]));

        try {
            $dbal->commit();
            self::fail('The commit was accepted.');
        } catch (ConnectionException) {
            $dbal->rollBack();
        }

        self::assertSame([0, 0], $this->values($adapter));

        $dbal->transactional(static fn (): mixed => $adapter->transaction(static fn (ConnectionAdapterInterface $c): int => $c->execute('UPDATE t SET v = 2 WHERE id = 2')));
        self::assertSame([0, 2], $this->values($adapter));
    }

    #[Test]
    public function noWorkRunsBeforeTheEndOfATransactionOfTheApplication(): void
    {
        $dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $queue = new AfterCommitQueue(new NullLogger());
        $manager = new DbalTransactionManager($dbal, new DbalTransactionConnectionAdapter($dbal, $queue), $queue);
        $ran = false;

        $dbal->transactional(static fn (): mixed => $manager->executeAtomic(static fn (): mixed => $manager->executeAtomic(static function () use ($manager, &$ran): void {
            $manager->afterCommit(static function () use (&$ran): void {
                $ran = true;
            });
        })));

        self::assertFalse($ran);
    }

    #[Test]
    public function aNestedTransactionDoesNotOpenAfterAFailureNorOutliveTheOuterOne(): void
    {
        $dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $adapter = new DbalTransactionConnectionAdapter($dbal);
        $this->fill($adapter);

        $thrown = $this->failureOf($adapter, function (ConnectionAdapterInterface $c) use ($dbal): void {
            // The whole transaction ends inside the nested one.
            $this->failureOf($c, static fn (): int|string => $dbal->executeStatement('ROLLBACK'));

            $refused = $this->failureOf($c, static fn (): string => 'never runs');
            self::assertStringStartsWith('The transaction has already failed', $refused->getMessage());
        });

        self::assertStringNotContainsString('already failed', $thrown->getMessage(), 'The caller gets the first failure.');
        self::assertSame([0, 0], $this->values($adapter));
    }

    #[Test]
    public function aStatementThatMysqlCommitsByItselfIsRefusedBeforeItRuns(): void
    {
        // SQLite that says it is MySQL: only the check before the statement is under test.
        $pdo = new class('sqlite::memory:') extends PDO {
            public function getAttribute(int $attribute): mixed
            {
                return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
            }
        };
        $pdo->beginTransaction();
        $guard = new TransactionGuard($pdo);
        $accepted = ['CREATE TEMPORARY TABLE x (id INT)', 'drop temporary table x', "CREATE  \n TEMPORARY TABLE x (id INT)", 'CREATE OR REPLACE TEMPORARY TABLE x (id INT)', 'CREATE/**/TEMPORARY TABLE x (id INT)', 'ROLLBACK TO SAVEPOINT x', "/* a */ SELECT '/* b */ DROP TABLE x'", 'SAVEPOINT x', 'SET @x = 1', 'UPDATE t SET v = 1', "INSERT INTO t (v) VALUES ('CREATE TABLE')", ''];
        $refused = ['CREATE TABLE x (id INT)', '  alter table x ADD y INT', "-- note\nDROP TABLE x", '/* note */ TRUNCATE x', '# note' . "\n" . 'CREATE UNIQUE INDEX i ON x (id)', 'RENAME TABLE x TO y', 'LOCK TABLES x WRITE', 'ALTER/**/TABLE x ADD y INT', '/*!40000 ALTER TABLE x ADD y INT */', 'ANALYZE TABLE x', 'OPTIMIZE TABLE x', 'FLUSH TABLES', 'SET autocommit=1', 'SET @@session.autocommit = 1'];

        foreach ([...$accepted, ...$refused] as $sql) {
            $guard->before($sql);
        }

        foreach ($accepted as $sql) {
            $guard->open();
            $guard->before($sql);
            $guard->close();
        }

        foreach ($refused as $sql) {
            $guard->open();

            try {
                $guard->before($sql);
                self::fail($sql . ' was accepted.');
            } catch (MiddagPersistenceException $middagPersistenceException) {
                self::assertStringContainsString('commits the open transaction', $middagPersistenceException->getMessage(), $sql);
            }

            $guard->close();
        }
    }

    #[Test]
    #[DataProvider('adapters')]
    public function aQueryWithCommentsBeforeAWordOfTheRuleIsAccepted(ConnectionAdapterInterface $adapter): void
    {
        $this->fill($adapter);

        $rows = $adapter->transaction(static fn (ConnectionAdapterInterface $c): array => [
            $c->fetch('/* a */ SELECT CASE WHEN v = 0 THEN 1 /* b */ END AS x FROM t WHERE id = 1'),
            $c->fetch("/* a */ SELECT '/* b */ COMMIT' AS x"),
        ]);

        self::assertSame([['x' => 1], ['x' => '/* b */ COMMIT']], $rows);
    }

    /**
     * The failure is in the second row, after the statement was accepted.
     */
    #[Test]
    #[DataProvider('adapters')]
    public function aFailureInTheMiddleOfACursorEndsTheTransactionWithNoTextOfTheDatabase(ConnectionAdapterInterface $adapter): void
    {
        $this->fill($adapter);
        $read = 0;

        $thrown = $this->failureOf($adapter, static function (ConnectionAdapterInterface $c) use (&$read): void {
            $c->execute('UPDATE t SET v = 1 WHERE id = 1');

            try {
                foreach ($c->cursor("SELECT 1 AS n UNION ALL SELECT json_extract('ana', '$')") as $row) {
                    ++$read;
                }
            } catch (MiddagPersistenceException) {
            }
        });

        self::assertSame(1, $read);
        self::assertInstanceOf(MiddagPersistenceException::class, $thrown);
        self::assertStringNotContainsString('JSON', $thrown->getMessage() . $thrown->getPrevious()?->getMessage());
        self::assertSame(0, $this->values($adapter)[1]);
    }

    #[Test]
    #[DataProvider('adapters')]
    public function aCommitThatTheDatabaseRefusesIsAFailureOfTheLibrary(ConnectionAdapterInterface $adapter): void
    {
        $this->fill($adapter);
        $adapter->execute('PRAGMA foreign_keys = ON');
        $adapter->execute('CREATE TABLE child (id INTEGER PRIMARY KEY, t_id INTEGER REFERENCES t (id) DEFERRABLE INITIALLY DEFERRED)');

        $thrown = $this->failureOf($adapter, static fn (ConnectionAdapterInterface $c): int => $c->execute('INSERT INTO child (id, t_id) VALUES (1, 99)'));

        self::assertInstanceOf(MiddagPersistenceException::class, $thrown);
        self::assertSame('SQL commit failed.', $thrown->getMessage(), 'The database refused it: nothing was saved.');
        self::assertStringEndsWith('19 FOREIGN KEY constraint failed', (string) $thrown->getPrevious()?->getMessage());
        self::assertSame([], $adapter->fetchAll('SELECT * FROM child'));
        self::assertSame('ok', $adapter->transaction(static fn (): string => 'ok'), 'The connection still serves.');
    }

    /**
     * The commit is done, and the connection falls before the answer.
     */
    #[Test]
    public function aCommitWithNoAnswerSaysThatTheDataMayBeSavedAndClearsTheCache(): void
    {
        $dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], (new Configuration())->setMiddlewares([new CommitWithNoAnswer()]));
        $queue = new AfterCommitQueue(new NullLogger());
        $adapter = new DbalTransactionConnectionAdapter($dbal, $queue);
        $this->fill($adapter);
        $steps = [];

        $thrown = $this->failureOf($adapter, static function (ConnectionAdapterInterface $c) use ($queue, $dbal, &$steps): void {
            $c->execute('UPDATE t SET v = 1 WHERE id = 1');
            $queue->addFirst(static function () use ($dbal, &$steps): void {
                $pdo = $dbal->getNativeConnection();
                $steps[] = ['clearing', $dbal->isTransactionActive() || ($pdo instanceof PDO && $pdo->inTransaction())];
            });
            $queue->add(static function () use (&$steps): void {
                $steps[] = 'job';
            });
        });

        self::assertSame([1, 0], $this->values($adapter));
        self::assertSame('SQL commit failed, and the data may have been saved. Look before you do it again.', $thrown->getMessage());
        self::assertSame([['clearing', false]], $steps, 'It runs when the connection is free again.');
        self::assertFalse($queue->isInside());
    }

    /**
     * The value of before is still the right one, and nobody has a doubt: the exception
     * and the log say the same.
     */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function aCommitThatWasRefusedClearsNothingAndHasNoDoubt(bool $byDoctrine): void
    {
        // Doctrine refuses before the database, whose commit would give no answer.
        $dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], (new Configuration())->setMiddlewares($byDoctrine ? [new CommitWithNoAnswer()] : []));
        $log = new ArrayLogger();
        $queue = new AfterCommitQueue($log);
        $adapter = new DbalTransactionConnectionAdapter($dbal, $queue, $log);
        $this->fill($adapter);
        $adapter->execute('PRAGMA foreign_keys = ON');
        $adapter->execute('CREATE TABLE child (id INTEGER PRIMARY KEY, t_id INTEGER REFERENCES t (id) DEFERRABLE INITIALLY DEFERRED)');
        $steps = [];

        $thrown = $this->failureOf($adapter, static function (ConnectionAdapterInterface $c) use ($queue, $dbal, $byDoctrine, &$steps): void {
            $c->execute('INSERT INTO child (id, t_id) VALUES (1, ?)', [$byDoctrine ? 1 : 99]);
            $step = static function () use (&$steps): void {
                $steps[] = 'ran';
            };
            $queue->addFirst($step);
            $queue->add($step);

            if ($byDoctrine) {
                $dbal->setRollbackOnly();
            }
        });

        self::assertSame('SQL commit failed.', $thrown->getMessage());
        self::assertSame([], $adapter->fetchAll('SELECT * FROM child'));
        self::assertSame([], $steps);
        self::assertSame([], $log->records);
        self::assertFalse($queue->isInside());
    }

    /**
     * Something of the application around the connection fails after the commit.
     */
    #[Test]
    public function aCommitThatFailsByAnythingElseIsNotTakenForARefusal(): void
    {
        $own = new DomainException('Of a middleware.');
        $dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], (new Configuration())->setMiddlewares([new CommitWithNoAnswer($own)]));
        $log = new ArrayLogger();
        $queue = new AfterCommitQueue($log);
        $adapter = new DbalTransactionConnectionAdapter($dbal, $queue, $log);
        $this->fill($adapter);
        $cleared = false;

        $thrown = $this->failureOf($adapter, static function (ConnectionAdapterInterface $c) use ($queue, &$cleared): void {
            $c->execute('UPDATE t SET v = 1 WHERE id = 1');
            $queue->addFirst(static function () use (&$cleared): void {
                $cleared = true;
            });
        });

        self::assertSame($own, $thrown);
        self::assertSame([1, 0], $this->values($adapter));
        self::assertTrue($cleared);
        self::assertSame(['SQL commit failed, and the data may have been saved. Look before you do it again.'], $log->messages('error'));
    }

    #[Test]
    public function aCommitWithNoAnswerSaysItOverPdoToo(): void
    {
        $pdo = new class('sqlite::memory:') extends PDO {
            public function commit(): bool
            {
                parent::commit();

                $lost = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
                $lost->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

                throw $lost;
            }
        };
        $adapter = new PdoConnectionAdapter($pdo);
        $this->fill($adapter);

        $thrown = $this->failureOf($adapter, static fn (ConnectionAdapterInterface $c): int => $c->execute('UPDATE t SET v = 1 WHERE id = 1'));

        self::assertSame('SQL commit failed, and the data may have been saved. Look before you do it again.', $thrown->getMessage());
        self::assertSame([1, 0], $this->values($adapter));
    }

    /**
     * Somebody still reads, so SQLite refuses the commit with a general state, and the
     * transaction stays open.
     */
    #[Test]
    public function aCommitThatFindsSqliteBusySaysThatNothingWasSaved(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'mfw-busy-');

        try {
            $adapter = new PdoConnectionAdapter(new PDO('sqlite:' . $file, options: [PDO::ATTR_TIMEOUT => 0]));
            $this->fill($adapter);
            $reading = (new PDO('sqlite:' . $file))->query('SELECT * FROM t');
            self::assertNotFalse($reading);
            $reading->fetch();

            $thrown = $this->failureOf($adapter, static fn (ConnectionAdapterInterface $c): int => $c->execute('UPDATE t SET v = 1 WHERE id = 1'));
            $reading->closeCursor();

            self::assertSame('SQL commit failed.', $thrown->getMessage());
            self::assertInstanceOf(PDOException::class, $thrown->getPrevious());
            self::assertSame('HY000', $thrown->getPrevious()->errorInfo[0] ?? null);
            self::assertSame([0, 0], $this->values($adapter));
        } finally {
            unlink($file);
        }
    }

    #[Test]
    #[TestWith(['23505', false])]
    #[TestWith(['40001', false])]
    #[TestWith(['40003', true])]
    #[TestWith(['08006', true])]
    #[TestWith(['HY000', true])]
    #[TestWith([null, true])]
    public function onlyARefusalOfTheServerSaysThatNothingWasSaved(?string $state, bool $mayBeSaved): void
    {
        // PDO goes on saying that the transaction is open after MySQL lost the connection.
        $pdo = new class('sqlite::memory:') extends PDO {
            public function getAttribute(int $attribute): mixed
            {
                return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
            }
        };
        $pdo->beginTransaction();
        $cause = new PDOException('x');
        $cause->errorInfo = $state === null ? null : [$state, 1, 'x'];

        self::assertSame($mayBeSaved, str_contains((new TransactionGuard($pdo))->commitFailure($cause), 'may have been saved'));
    }

    /**
     * What a change of table does in MySQL when it comes by another way: the first part
     * is saved, and the work goes on to fail, by itself or at the commit.
     */
    #[Test]
    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([false, false])]
    public function aTransactionThatWasSavedInTheMiddleClearsTheCache(bool $isNested, bool $throws): void
    {
        $dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $pdo = $dbal->getNativeConnection();
        self::assertInstanceOf(PDO::class, $pdo);
        $queue = new AfterCommitQueue(new NullLogger());
        $log = new ArrayLogger();
        $adapter = new DbalTransactionConnectionAdapter($dbal, $queue, $log);
        $this->fill($adapter);
        $steps = [];

        $work = static function (ConnectionAdapterInterface $c) use ($queue, $pdo, $throws, &$steps): void {
            $c->execute('UPDATE t SET v = 1 WHERE id = 1');
            $queue->addFirst(static function () use (&$steps): void {
                $steps[] = 'clearing';
            });
            $pdo->exec('COMMIT');

            if ($throws) {
                throw new DomainException('Of the application.');
            }
        };
        $thrown = $this->failureOf($adapter, $isNested ? static fn (ConnectionAdapterInterface $c): mixed => $c->transaction($work) : $work);

        self::assertSame([1, 0], $this->values($adapter));
        self::assertSame(['clearing'], $steps);
        self::assertSame($throws, $thrown instanceof DomainException);
        // The exception of the application does not say it, so the log does, once.
        self::assertSame($throws ? [TransactionGuard::ENDED] : [], array_column($log->records, 'message'));
        self::assertStringContainsString('may have been saved', $throws ? TransactionGuard::ENDED : $thrown->getMessage());
        self::assertFalse($queue->isInside());
    }

    #[Test]
    public function aTransactionThatWasUndoneClearsNothing(): void
    {
        $dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $queue = new AfterCommitQueue(new NullLogger());
        $log = new ArrayLogger();
        $adapter = new DbalTransactionConnectionAdapter($dbal, $queue, $log);
        $cleared = false;

        $this->failureOf($adapter, static function () use ($queue, &$cleared): never {
            $queue->addFirst(static function () use (&$cleared): void {
                $cleared = true;
            });

            throw new DomainException('Of the application.');
        });

        self::assertFalse($cleared);
        self::assertSame([], $log->records);
    }

    /**
     * As SQLite does when its disk is full: what runs next would be saved alone.
     */
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function aTransactionThatTheDatabaseEndedByItselfSavesNothingAfterIt(bool $isLastStep): void
    {
        $dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $shared = $dbal->getNativeConnection();
        self::assertInstanceOf(PDO::class, $shared);
        $alone = new PDO('sqlite::memory:');

        foreach ([[new DbalTransactionConnectionAdapter($dbal), $shared], [new PdoConnectionAdapter($alone), $alone]] as [$adapter, $pdo]) {
            $this->fill($adapter);

            $thrown = $this->failureOf($adapter, static function (ConnectionAdapterInterface $c) use ($pdo, $isLastStep): void {
                $c->execute('UPDATE t SET v = 1 WHERE id = 1');
                $pdo->exec('ROLLBACK');

                if (!$isLastStep) {
                    $c->execute('UPDATE t SET v = 1 WHERE id = 2');
                }
            });

            self::assertSame('The database ended the transaction before its commit, so part or all of it may have been saved. Look before you do it again.', $thrown->getMessage());
            self::assertNotContains(1, $this->values($adapter));

            $adapter->transaction(static fn (ConnectionAdapterInterface $c): int => $c->execute('UPDATE t SET v = 1 WHERE id = 2'));
            self::assertContains(1, $this->values($adapter), 'The connection still serves.');
        }
    }

    /**
     * The text of a trigger, on SQLite, has the state of a broken constraint.
     */
    #[Test]
    #[DataProvider('adapters')]
    public function theCauseHasNoTextOfWhoWroteTheTrigger(ConnectionAdapterInterface $adapter): void
    {
        $this->fill($adapter);
        $adapter->execute("CREATE TRIGGER t_no BEFORE INSERT ON t BEGIN SELECT RAISE(ABORT, 'ana is not welcome'); END");

        $thrown = $this->failureOf($adapter, static fn (ConnectionAdapterInterface $c): int => $c->execute('INSERT INTO t (id, v) VALUES (77, 0)'));

        self::assertStringNotContainsString('ana', $thrown->getMessage() . $thrown->getPrevious()?->getMessage());
        self::assertStringStartsWith('SQLSTATE[', (string) $thrown->getPrevious()?->getMessage());
    }

    /**
     * @return iterable<string, array{ConnectionAdapterInterface}>
     */
    public static function adapters(): iterable
    {
        yield 'over PDO' => [new PdoConnectionAdapter(new PDO('sqlite::memory:'))];

        yield 'standalone composition' => [self::composed()];
    }

    #[Test]
    public function aTransactionThatTheWorkLeftOpenIsNotReportedAsSaved(): void
    {
        $dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $adapter = new DbalTransactionConnectionAdapter($dbal);
        $this->fill($adapter);

        foreach ([false, true] as $rollbackOnly) {
            $thrown = $this->failureOf($adapter, static function (ConnectionAdapterInterface $c) use ($dbal, $rollbackOnly): void {
                $c->execute('UPDATE t SET v = 1 WHERE id = 1');
                $dbal->beginTransaction();

                if ($rollbackOnly) {
                    $dbal->setRollbackOnly();
                }
            });

            self::assertStringContainsString('left open a transaction', $thrown->getMessage());
            self::assertSame(0, $dbal->getTransactionNestingLevel());
            self::assertSame([0, 0], $this->values($adapter));
        }
    }

    private static function composed(): DbalTransactionConnectionAdapter
    {
        return new DbalTransactionConnectionAdapter(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
    }

    private function fill(ConnectionAdapterInterface $adapter): void
    {
        $adapter->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, v INTEGER NOT NULL)');
        $adapter->execute('INSERT INTO t (id, v) VALUES (1, 0), (2, 0)');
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
     * @return list<int>
     */
    private function values(ConnectionAdapterInterface $adapter): array
    {
        return array_map(static fn (array $row): int => (int) $row['v'], array_values($adapter->fetchAll('SELECT v FROM t ORDER BY id')));
    }
}
