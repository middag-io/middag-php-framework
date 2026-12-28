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

use Doctrine\DBAL\Connection;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Throwable;

/**
 * The transaction manager of the standalone composition, over the one
 * connection that the adapter, the queue and the application share.
 *
 * An inner boundary is a savepoint: a failure in it undoes the inner work
 * alone, and the outer one may still commit. A failed statement ends the
 * boundary that it ran in, also when the operation caught the exception.
 *
 * @internal
 */
final readonly class DbalTransactionManager implements TransactionManagerInterface
{
    public function __construct(
        private Connection $connection,
        private DbalTransactionConnectionAdapter $adapter,
        private AfterCommitQueue $afterCommit,
    ) {}

    public function executeAtomic(callable $operation): mixed
    {
        return $this->adapter->transaction(static fn (): mixed => $operation());
    }

    public function executeGraceful(callable $operation): mixed
    {
        if ($this->connection->isTransactionActive()) {
            return $this->executeAtomic($operation);
        }

        try {
            return $this->executeAtomic($operation);
        } catch (Throwable $throwable) {
            return $throwable;
        }
    }

    public function afterCommit(callable $work): void
    {
        if ($this->adapter->seesTheEndOfItsTransaction()) {
            $this->afterCommit->add($work);

            return;
        }

        $this->afterCommit->refuse('the transaction was opened on the connection outside the library.');
    }
}
