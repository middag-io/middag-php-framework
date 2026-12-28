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
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\TransactionRolledBack;
use Doctrine\DBAL\Query;
use PDO;
use PDOException;
use SensitiveParameter;
use Throwable;
use WeakMap;

/**
 * Tells the transaction guard of a connection about a statement that failed on
 * the DBAL connection, outside the adapter: caught there, it would otherwise
 * leave the transaction free to commit what was done around it.
 *
 * A table that does not exist is not told. Symfony reads that answer to create
 * the table of a queue, and then sends again.
 *
 * @internal
 */
final class FailureReportingMiddleware implements Middleware
{
    private const string NO_TABLE = '~no such table|Base table or view not found|relation "[^"]*" does not exist~i';

    /** @var WeakMap<object, Closure(Throwable): void> by native connection */
    private WeakMap $listeners;

    public function __construct()
    {
        $this->listeners = new WeakMap();
    }

    /**
     * @param Closure(Throwable): void $listener
     */
    public function listen(object $nativeConnection, Closure $listener): void
    {
        $this->listeners[$nativeConnection] = $listener;
    }

    /**
     * @template T
     *
     * @param Closure(): T $statement
     *
     * @return T
     */
    public function watch(mixed $nativeConnection, Closure $statement): mixed
    {
        try {
            return $statement();
        } catch (Throwable $failure) {
            if (\is_object($nativeConnection) && isset($this->listeners[$nativeConnection]) && 1 !== preg_match(self::NO_TABLE, $failure->getMessage())) {
                $this->listeners[$nativeConnection]($failure);
            }

            throw $failure;
        }
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly FailureReportingMiddleware $reporting)
            {
                parent::__construct($driver);
            }

            public function getExceptionConverter(): ExceptionConverter
            {
                $converter = parent::getExceptionConverter();

                return new readonly class($converter) implements ExceptionConverter {
                    public function __construct(private ExceptionConverter $converter) {}

                    public function convert(Exception $exception, ?Query $query): DriverException
                    {
                        // The one kind of failed commit after which DBAL does not roll back again.
                        return $exception instanceof AbortedTransaction ? new TransactionRolledBack($exception, $query) : $this->converter->convert($exception, $query);
                    }
                };
            }

            public function connect(
                #[SensitiveParameter]
                array $params,
            ): Connection {
                return new class(parent::connect($params), $this->reporting) extends AbstractConnectionMiddleware {
                    public function __construct(Connection $connection, private readonly FailureReportingMiddleware $reporting)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        $native = $this->getNativeConnection();
                        $statement = $this->reporting->watch($native, fn (): Statement => parent::prepare($sql));

                        return new class($statement, $this->reporting, $native) extends AbstractStatementMiddleware {
                            public function __construct(Statement $statement, private readonly FailureReportingMiddleware $reporting, private readonly mixed $native)
                            {
                                parent::__construct($statement);
                            }

                            public function execute(): Result
                            {
                                return $this->reporting->watch($this->native, fn (): Result => parent::execute());
                            }
                        };
                    }

                    public function commit(): void
                    {
                        $pdo = $this->getNativeConnection();

                        // PostgreSQL answers the commit of a transaction that a
                        // failed statement aborted by rolling it back, with no error.
                        if ($pdo instanceof PDO && 'pgsql' === $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
                            try {
                                $pdo->prepare('SELECT 1')->execute();
                            } catch (PDOException $pdoException) {
                                parent::rollBack();

                                throw new AbortedTransaction('A statement failed inside the transaction, so nothing of it was committed: ' . $pdoException->getMessage(), 0, $pdoException);
                            }
                        }

                        parent::commit();
                    }

                    public function query(string $sql): Result
                    {
                        return $this->reporting->watch($this->getNativeConnection(), fn (): Result => parent::query($sql));
                    }

                    public function exec(string $sql): int|string
                    {
                        return $this->reporting->watch($this->getNativeConnection(), fn (): int|string => parent::exec($sql));
                    }
                };
            }
        };
    }
}
