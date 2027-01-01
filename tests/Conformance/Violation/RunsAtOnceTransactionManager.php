<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Database\Contract\TransactionManagerInterface;
use PDO;
use Throwable;

/**
 * A manager that runs the work when it is asked, and not after the commit.
 *
 * @internal
 */
final readonly class RunsAtOnceTransactionManager implements TransactionManagerInterface
{
    public function __construct(private PDO $pdo) {}

    public function executeAtomic(callable $operation): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $operation();
        }

        $this->pdo->beginTransaction();

        try {
            $result = $operation();
            $this->pdo->commit();

            return $result;
        } catch (Throwable $throwable) {
            $this->pdo->rollBack();

            throw $throwable;
        }
    }

    public function executeGraceful(callable $operation): mixed
    {
        try {
            return $this->executeAtomic($operation);
        } catch (Throwable $throwable) {
            return $throwable;
        }
    }

    public function afterCommit(callable $work): void
    {
        $work();
    }
}
