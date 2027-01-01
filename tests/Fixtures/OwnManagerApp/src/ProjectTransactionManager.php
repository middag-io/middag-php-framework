<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\OwnManagerApp\src;

use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The project's transaction manager.
 *
 * @internal
 */
#[Exclude]
final class ProjectTransactionManager implements TransactionManagerInterface
{
    public function executeAtomic(callable $operation): mixed
    {
        return $operation();
    }

    public function executeGraceful(callable $operation): mixed
    {
        return $operation();
    }

    public function afterCommit(callable $work): void
    {
        $work();
    }
}
