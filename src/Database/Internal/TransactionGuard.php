<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Internal;

use Middag\Framework\Exception\MiddagPersistenceException;
use PDO;
use PDOException;
use Throwable;
use WeakMap;

/**
 * What is left of the transaction of one PDO connection.
 *
 * The engines do not agree on what follows a failed statement that the code
 * caught. PostgreSQL refuses the rest and turns the commit into a rollback with
 * no error, MySQL goes on after a repeated key and undoes everything after a
 * deadlock, and what runs next is saved alone. A change of table commits what
 * came before it in MySQL. So here the first failure, of a statement or of an
 * inner part, ends the whole transaction: nothing else runs in it, and it never
 * commits.
 *
 * The adapter that opens the transaction holds the guard and asks it before and
 * after each statement. A guard with no open transaction accepts everything.
 *
 * @internal
 */
final class TransactionGuard
{
    /** What is said when the database ended the transaction by itself. */
    public const string ENDED = 'The database ended the transaction before its commit, so part or all of it may have been saved. Look before you do it again.';

    /** What is said when the commit failed, and nobody refused it. */
    public const string NO_ANSWER = 'SQL commit failed, and the data may have been saved. Look before you do it again';

    /** White space and comments, except the ones with `!`, which MySQL and MariaDB run. */
    private const string GAP = '(?>\s|/\*(?!M?!).*?\*/|--[^\n]*\n|\#[^\n]*\n)';

    /** The statements that begin or end a transaction, except the ones of a savepoint. */
    private const string CONTROL = '(?:BEGIN|START' . self::GAP . '+TRANSACTION|COMMIT|END|ABORT|PREPARE' . self::GAP . '+TRANSACTION|ROLLBACK(?!' . self::GAP . '+(?:(?:WORK|TRANSACTION)' . self::GAP . '+)?TO\b))\b';

    /** The statements that commit the open transaction of MySQL and MariaDB before they run. */
    private const string IMPLICIT_COMMIT = '(?:(?:CREATE|DROP)\b(?!' . self::GAP . '+(?:OR' . self::GAP . '+REPLACE' . self::GAP . '+)?TEMPORARY\b)'
        . '|(?:ALTER|RENAME|TRUNCATE|GRANT|REVOKE|ANALYZE|OPTIMIZE|REPAIR|CHECK|FLUSH|RESET|INSTALL|UNINSTALL)\b|LOCK' . self::GAP . '+TABLES?\b'
        . '|SET' . self::GAP . '+(?:(?:SESSION|LOCAL)' . self::GAP . '+|@@(?:SESSION\.|LOCAL\.)?)?AUTOCOMMIT\b)';

    private bool $open = false;

    private ?Throwable $failure = null;

    /** Whether the database was seen to end the transaction by itself. */
    private bool $ended = false;

    /** @var WeakMap<Throwable, true> what was thrown only because the transaction had already failed */
    private WeakMap $refusals;

    public function __construct(private readonly PDO $pdo)
    {
        $this->refusals = new WeakMap();
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    public function open(): void
    {
        $this->open = true;
    }

    public function close(): void
    {
        $this->open = false;
        $this->failure = null;
        $this->ended = false;
    }

    /**
     * The transaction can no longer commit. Only the first failure is kept.
     */
    public function fail(Throwable $failure): void
    {
        if ($this->open) {
            $this->failure ??= $failure;
        }
    }

    /**
     * What the caller of a boundary receives when its work threw: the exception
     * itself, or the first failure when the work only ran into the end of the
     * transaction.
     */
    public function reasonOf(Throwable $thrown): Throwable
    {
        return isset($this->refusals[$thrown]) ? $this->failure ?? $thrown : $thrown;
    }

    /**
     * Before a statement.
     *
     * @throws MiddagPersistenceException when the transaction has failed or is over, or when the statement would end it
     */
    public function before(string $sql = ''): void
    {
        if (!$this->open) {
            return;
        }

        $this->refuseAfterAFailure();
        $this->after();

        $reason = match (true) {
            preg_match('~^' . self::GAP . '*+' . self::CONTROL . '~is', $sql) === 1 => 'This statement begins or ends a transaction, and transaction() does it.',
            $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                && preg_match('~^' . self::GAP . '*(?:/\*M?!\d*\s*)?' . self::IMPLICIT_COMMIT . '~is', $sql) === 1 => 'This statement commits the open transaction in MySQL and MariaDB, so it does not run inside one. Run it before or after the transaction.',
            default => null,
        };

        if ($reason !== null) {
            $refusal = new MiddagPersistenceException($reason);
            $this->fail($refusal);

            throw $refusal;
        }
    }

    /**
     * After a statement that succeeded.
     *
     * @throws MiddagPersistenceException when the server has ended the transaction
     */
    public function after(): void
    {
        if ($this->open && $this->hasEnded()) {
            $ended = new MiddagPersistenceException(self::ENDED);
            $this->fail($ended);

            throw $ended;
        }
    }

    /**
     * @throws MiddagPersistenceException when the transaction has failed
     */
    public function refuseAfterAFailure(): void
    {
        if ($this->failure instanceof Throwable) {
            $refusal = new MiddagPersistenceException('The transaction has already failed, and nothing else runs in it.', 0, $this->failure);
            $this->refusals[$refusal] = true;

            throw $refusal;
        }
    }

    /**
     * Before the commit: throws the first failure, also when the work caught it.
     *
     * @throws Throwable
     */
    public function assertCanCommit(): void
    {
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        // A statement that ran outside the adapter, such as the one of a queue
        // on the same connection, can have failed too. The server answers it:
        // PostgreSQL refuses any statement, and MySQL reports its state again.
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            try {
                $this->pdo->prepare('SELECT 1')->execute();
            } catch (PDOException $pdoException) {
                throw new MiddagPersistenceException('A statement failed inside the transaction, which cannot commit.', 0, DriverFailure::withoutValues($pdoException));
            }
        }

        $this->after();
    }

    /**
     * Whether a commit that failed was refused, so that nothing was saved. Only an
     * answer of the database says so: with the connection lost, the commit may have
     * been done before. With no error of a database, Doctrine refused to send it.
     */
    public function refusedTheCommit(?PDOException $cause): bool
    {
        return !$cause instanceof PDOException
            || preg_match('/^(?:23|40(?!003))/', (string) ($cause->errorInfo[0] ?? '')) === 1
            || ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' && !$this->hasEnded());
    }

    /**
     * What the caller reads when the commit itself failed.
     */
    public function commitFailure(?PDOException $cause): string
    {
        return $this->refusedTheCommit($cause) ? 'SQL commit failed' : self::NO_ANSWER;
    }

    /**
     * Whether the database ended the transaction by itself. Before PHP 8.4, PDO
     * says of SQLite only what PDO did, so the database is asked: it opens a
     * transaction only where there is none. The one that it opened by that answer
     * is undone with the rest, so the answer is kept.
     */
    public function hasEnded(): bool
    {
        return $this->ended = $this->ended || $this->isOver();
    }

    private function isOver(): bool
    {
        if (!$this->pdo->inTransaction()) {
            return true;
        }

        if (PHP_VERSION_ID >= 80_400 || $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            return false;
        }

        try {
            return $this->pdo->exec('BEGIN') !== false;
        } catch (PDOException) {
            return false;
        }
    }
}
