<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Cache\Internal;

use Closure;
use Doctrine\DBAL\Connection;
use Middag\Framework\Database\AfterCommitQueue;
use PDO;

/**
 * What the cache has to know of the transaction: whether one is open, and
 * whether its end is seen.
 *
 * The queue of the work after the commit knows the transactions that the
 * library opened. One opened by hand, on Doctrine or on PDO, is found only
 * where the connection is given, and nobody tells its end.
 *
 * Both arrive as closures, so a cache that is read does not build the database
 * services before it needs them, and never connects to the database.
 *
 * @internal
 */
final class OpenTransaction
{
    private ?AfterCommitQueue $known = null;

    /**
     * @param Closure(): AfterCommitQueue $queue
     * @param null|Closure(): Connection  $connection
     */
    public function __construct(
        private readonly Closure $queue,
        private readonly ?Closure $connection = null,
    ) {}

    public function isOpen(): bool
    {
        return $this->endIsSeen() || $this->isOpenByHand();
    }

    /**
     * Whether a transaction is open, and the work given to
     * {@see self::afterCommit()} runs after its commit, before the one of the
     * application, which may read the cache.
     */
    public function endIsSeen(): bool
    {
        return $this->queue()->isOpen();
    }

    /**
     * @param callable(): void $work
     * @param string           $name what it clears: the same clearing runs once
     */
    public function afterCommit(callable $work, string $name = ''): void
    {
        $this->queue()->addFirst($work, $name);
    }

    /**
     * Something was cleared at once, because no boundary is open.
     *
     * @param callable(): void $work what clears it again
     * @param string           $name what it clears
     */
    public function cleared(callable $work, string $name): void
    {
        $this->queue()->cleared($work, $name);
    }

    private function queue(): AfterCommitQueue
    {
        return $this->known ??= ($this->queue)();
    }

    private function isOpenByHand(): bool
    {
        $connection = $this->connection instanceof Closure ? ($this->connection)() : null;

        if (!$connection instanceof Connection || !$connection->isConnected()) {
            return false;
        }

        if ($connection->isTransactionActive()) {
            return true;
        }

        $pdo = $connection->getNativeConnection();

        return $pdo instanceof PDO && $pdo->inTransaction();
    }
}
