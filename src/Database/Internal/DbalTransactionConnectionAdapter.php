<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Internal;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Generator;
use LogicException;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\Enum\Capability;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use PDO;
use PDOException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The connection of the standalone composition: {@see PdoConnectionAdapter}
 * over the native PDO of a DBAL connection, with the transaction opened on the
 * DBAL connection.
 *
 * DBAL counts the transactions it opens. One opened on the PDO behind its back
 * made DBAL try to open a second one as soon as something else used it, such
 * as a dispatch to `doctrine://`, and PDO refused it. Opened here, that second
 * one is a savepoint of the first. A nested {@see self::transaction()} joins the
 * first one.
 *
 * The first failure, of a statement or of a nested one, ends the whole
 * transaction, also when the work catches the exception
 * ({@see TransactionGuard}), and also a failure on the DBAL connection itself
 * ({@see FailureReportingMiddleware}). In a transaction that the application began on the
 * DBAL connection, the failure marks it to be undone, so its commit fails.
 *
 * @internal
 */
final readonly class DbalTransactionConnectionAdapter implements ConnectionAdapterInterface
{
    private PDO $pdo;

    private PdoConnectionAdapter $adapter;

    private TransactionGuard $guard;

    private AfterCommitQueue $afterCommit;

    private LoggerInterface $logger;

    public function __construct(private Connection $connection, ?AfterCommitQueue $afterCommit = null, ?LoggerInterface $logger = null)
    {
        $pdo = $connection->getNativeConnection();

        if (!$pdo instanceof PDO) {
            throw new LogicException(sprintf('The database connection needs a PDO driver, and this one gives %s.', get_debug_type($pdo)));
        }

        $this->pdo = $pdo;
        $this->guard = new TransactionGuard($pdo);

        foreach ($connection->getConfiguration()->getMiddlewares() as $middleware) {
            if ($middleware instanceof FailureReportingMiddleware) {
                $middleware->listen($pdo, $this->guard->fail(...));
            }
        }

        $this->adapter = new PdoConnectionAdapter($pdo);
        $this->logger = $logger ?? new ErrorLogFallbackLogger();
        $this->afterCommit = $afterCommit ?? new AfterCommitQueue($this->logger);
    }

    /**
     * Whether the connection has no transaction, or only the ones that
     * {@see self::transaction()} opened. One that was opened on the DBAL
     * connection or on PDO by hand ends where nobody tells this class.
     */
    public function seesTheEndOfItsTransaction(): bool
    {
        if ($this->afterCommit->isOpen()) {
            return $this->connection->getTransactionNestingLevel() === 1;
        }

        return !$this->connection->isTransactionActive() && !$this->pdo->inTransaction();
    }

    public function transaction(callable $work): mixed
    {
        if ($this->connection->isTransactionActive()) {
            return $this->nested($work);
        }

        $unknown = false;

        try {
            $result = $this->outermost($work, $unknown);
        } catch (Throwable $throwable) {
            // After the rollback: what clears the cache may use this connection.
            $unknown ? $this->afterCommit->endUnknown() : $this->afterCommit->rollback();

            throw $throwable;
        }

        // After everything else: what runs here undoes nothing any more.
        $this->afterCommit->commit();

        return $result;
    }

    public function supports(Capability $feature): bool
    {
        return $this->adapter->supports($feature);
    }

    public function dialect(): SqlDialectInterface
    {
        return $this->adapter->dialect();
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->run(fn (): int => $this->adapter->execute($sql, $params), $sql);
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        return $this->run(fn (): ?array => $this->adapter->fetch($sql, $params), $sql);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->run(fn (): array => $this->adapter->fetchAll($sql, $params), $sql);
    }

    public function insert(string $table, array $record): int
    {
        return $this->run(fn (): int => $this->adapter->insert($table, $record));
    }

    public function update(string $table, array $record): void
    {
        $this->run(function () use ($table, $record): void {
            $this->adapter->update($table, $record);
        });
    }

    public function delete(string $table, array $conditions): void
    {
        $this->run(function () use ($table, $conditions): void {
            $this->adapter->delete($table, $conditions);
        });
    }

    public function find(string $table, array $conditions): ?array
    {
        return $this->run(fn (): ?array => $this->adapter->find($table, $conditions));
    }

    public function findAll(string $table, array $conditions = []): array
    {
        return $this->run(fn (): array => $this->adapter->findAll($table, $conditions));
    }

    public function cursor(string $sql, array $params = []): iterable
    {
        $rows = $this->run(fn (): iterable => $this->adapter->cursor($sql, $params), $sql);

        return (function () use ($rows): Generator {
            try {
                yield from $rows;
            } catch (MiddagPersistenceException $middagPersistenceException) {
                $this->guard->fail($middagPersistenceException);

                throw $middagPersistenceException;
            }
        })();
    }

    /**
     * One statement, as the open transaction accepts it.
     *
     * @template T
     *
     * @param Closure(): T $statement
     *
     * @return T
     */
    private function run(Closure $statement, string $sql = ''): mixed
    {
        $this->guard->before($sql);

        try {
            $result = $statement();
        } catch (MiddagPersistenceException $middagPersistenceException) {
            // A refusal before the database, such as an empty record, undoes nothing.
            if ($middagPersistenceException->getPrevious() instanceof PDOException) {
                $this->guard->fail($middagPersistenceException);
            }

            throw $middagPersistenceException;
        }

        $this->guard->after();

        return $result;
    }

    /**
     * The work closed every transaction that it opened on the DBAL connection.
     * With one left open, the commit of DBAL would only release its savepoint.
     *
     * @throws MiddagPersistenceException when it did not
     */
    private function assertLevel(int $level): void
    {
        if ($this->connection->getTransactionNestingLevel() !== $level) {
            throw new MiddagPersistenceException('The work left open a transaction that it began on the connection, or ended one that it did not begin.');
        }
    }

    /**
     * Takes the count of DBAL back to a level that is about to be undone.
     *
     * A nested commit lowers the count even when it fails, and a nested
     * rollback does not: after the server ends the transaction its savepoints
     * are gone, and the count would stay up for the life of the connection.
     */
    private function unwind(int $level): void
    {
        while (($current = $this->connection->getTransactionNestingLevel()) > $level) {
            foreach (['commit', 'rollBack'] as $leave) {
                try {
                    $this->connection->{$leave}();
                } catch (Throwable) {
                }

                if ($this->connection->getTransactionNestingLevel() < $current) {
                    continue 2;
                }
            }

            return;
        }
    }

    /**
     * The transaction itself; its list of work after the commit stays open.
     *
     * @param bool $unknown whether it failed and may have been saved: its commit
     *                      had no answer, or the database had ended it
     */
    private function outermost(callable $work, bool &$unknown): mixed
    {
        $this->connection->beginTransaction();
        $this->guard->open();
        $this->afterCommit->open();

        try {
            $result = $this->afterCommit->during($work, $this);
            $this->guard->assertCanCommit();
            $this->assertLevel(1);
            // Whatever it throws, unless the database is known to have refused it.
            $unknown = true;
            $this->commit($unknown);

            return $result;
        } catch (Throwable $throwable) {
            $ended = $this->guard->hasEnded();
            $unknown = $unknown || $ended;

            // Whoever called receives an exception that is not of the library, and does not say it.
            if ($unknown && !$throwable instanceof MiddagPersistenceException) {
                $this->logger->error($ended ? TransactionGuard::ENDED : TransactionGuard::NO_ANSWER . '.', ['exception' => $throwable]);
            }

            try {
                $this->unwind(1);

                // DBAL leaves the transaction when its commit fails.
                if ($this->connection->isTransactionActive()) {
                    $this->connection->rollBack();
                }

                // SQLite does not, when a constraint waited for the commit.
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } catch (Throwable) {
                // The caller needs the first failure, not the one of the rollback.
            }

            throw $this->guard->reasonOf($throwable);
        } finally {
            $this->guard->close();
        }
    }

    /**
     * @param bool $unknown false when the commit was refused, so that nothing was saved
     */
    private function commit(bool &$unknown): void
    {
        try {
            $this->connection->commit();
        } catch (DbalException $dbalException) {
            $cause = $dbalException;

            while ($cause instanceof Throwable && !$cause instanceof PDOException) {
                $cause = $cause->getPrevious();
            }

            $cause = $cause instanceof PDOException ? $cause : null;
            $unknown = !$this->guard->refusedTheCommit($cause);

            throw new MiddagPersistenceException($this->guard->commitFailure($cause) . '.', 0, $cause instanceof PDOException ? DriverFailure::withoutValues($cause) : $dbalException);
        }
    }

    /**
     * A part of the open transaction: it commits with it, and its failure ends it.
     *
     * The transaction may be one that the application began on the DBAL
     * connection. Its end is not seen from here, so it has no list of work after
     * the commit, and the mark of DBAL is what refuses its commit.
     */
    private function nested(callable $work): mixed
    {
        $this->guard->refuseAfterAFailure();

        $level = $this->connection->getTransactionNestingLevel();
        $listed = $this->afterCommit->isOpen();
        $ours = $this->guard->isOpen();
        $this->guard->open();

        if ($listed) {
            $this->afterCommit->open();
        }

        try {
            $result = $this->afterCommit->during($work, $this);
            $this->guard->assertCanCommit();
            $this->assertLevel($level);
        } catch (Throwable $throwable) {
            $failure = $this->guard->reasonOf($throwable);
            $this->guard->fail($failure);

            if ($listed) {
                $this->guard->hasEnded() ? $this->afterCommit->endUnknown() : $this->afterCommit->rollback();
            }

            $this->unwind($level);

            if (!$ours && $this->connection->isTransactionActive()) {
                $this->connection->setRollbackOnly();
            }

            throw $failure;
        } finally {
            if (!$ours) {
                $this->guard->close();
            }
        }

        if ($listed) {
            $this->afterCommit->commit();
        }

        return $result;
    }
}
