<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Contract;

use Middag\Framework\Database\AfterCommitQueue;
use Throwable;

/**
 * Contract for a transaction manager offering atomic and graceful boundaries.
 *
 * The atomic boundary is the classic "run inside a transaction; roll back and
 * re-throw on failure". The graceful boundary instead returns the caught
 * Throwable at the outermost boundary, after the rollback, and re-throws inside
 * another one. This lets domain code run inside a transaction without every
 * failure tearing down the host request cycle.
 *
 * On every host the first failure ends the whole transaction, also when the
 * code catches the exception: nothing that was written before it stays, and
 * nothing that is written after it does. No part of a transaction fails alone.
 * A repeated key that the statement itself accepts, such as one with
 * {@see SqlDialectInterface::upsertClause()}, is not a failure.
 *
 * Host adapters (e.g. Moodle's delegated transactions, WordPress) implement
 * this against their own transaction API.
 *
 * A host port (FW-024): the Moodle and WordPress adapters implement it.
 *
 * @api
 */
interface TransactionManagerInterface
{
    /**
     * Execute a callback inside an atomic transaction boundary.
     *
     * The transaction rolls back and the exception propagates on any failure.
     *
     * Nesting: inside an open boundary (depth > 0) the call opens an inner
     * boundary. On success the inner work commits with the outermost boundary,
     * never before it. On a failure it rethrows the same Throwable, and the
     * whole transaction has ended. When the outer operation catches it and goes
     * on, the outermost call saves nothing and throws that first failure at the
     * end. An exception that the outer operation throws by itself reaches the
     * caller as it is.
     *
     * @template T
     *
     * @param callable(): T $operation Business logic to run
     *
     * @return T
     *
     * @throws Throwable Any exception thrown by the operation
     */
    public function executeAtomic(callable $operation): mixed;

    /**
     * Execute a callback inside a transaction boundary, catching failures.
     *
     * Only the outermost boundary (depth 0) catches: on a failure it rolls the
     * transaction back, and only after the rollback returns the Throwable
     * instead of propagating it. Inside an open boundary (depth > 0) the call
     * behaves as {@see executeAtomic()}: it rethrows the same Throwable, and
     * the whole transaction has ended. When the outer operation caught it, the
     * outermost call returns that first failure.
     *
     * The operation must not return a Throwable. The boundary cannot tell a
     * returned Throwable from a caught one: it commits the transaction and
     * returns the value, so the caller reads a committed write as a failure.
     * An operation that has a Throwable to report throws it.
     *
     * @template T
     *
     * @param callable(): T $operation Business logic to run
     *
     * @return T|Throwable the Throwable on a graceful rollback, otherwise the result
     */
    public function executeGraceful(callable $operation): mixed;

    /**
     * Run a work after the commit.
     *
     * Inside a boundary the work runs after the outermost commit, in the order
     * of registration. Outside one it runs now. What was registered in a part
     * that was undone never runs. Work registered by a work goes to the end of
     * the same list.
     *
     * It is for what may be lost. A work that fails is told to the log: it
     * stops no other, undoes nothing, and nothing is thrown. Where the
     * implementation sees a transaction and cannot see its end, such as one
     * opened outside the library, the work does not run, and the log says it.
     *
     * Do not clear a cache in it: that clearing could be lost in the same way. Clear
     * the cache of the library directly, inside the boundary, and the library clears it
     * after the commit.
     *
     * An implementation uses {@see AfterCommitQueue}, one for the manager and
     * for `transaction()` of the connection, since both open a transaction.
     *
     * @param callable(): void $work
     */
    public function afterCommit(callable $work): void;
}
