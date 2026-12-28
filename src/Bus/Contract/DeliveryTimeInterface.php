<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Contract;

use InvalidArgumentException;

/**
 * Lets a handler that runs for long ask for more time for the message in hand.
 *
 * A queue offers a message again when its delivery takes longer than the queue
 * allows, and then a second worker does the same work. A handler that works in
 * steps calls {@see self::extend()} between them:
 *
 *     foreach ($pages as $page) {
 *         $this->time->extend(300);
 *         $this->import($page);
 *     }
 *
 * Where nothing takes the message back (the queue has no such limit, or the
 * handler runs with no queue, inside a request), the call does nothing, so the
 * same handler runs everywhere.
 *
 * Ask before a transaction, and not inside it. When the queue is in the same
 * database, the other workers see the new time only after the commit, and a
 * transaction that is undone takes it back; the message stays with this worker,
 * and the next call asks again.
 *
 * It does not promise that only one process has the work. A host may start the
 * same work again for a reason of its own, and the call may come too late, so
 * work that must not happen twice still checks its effect.
 *
 * @api
 */
interface DeliveryTimeInterface
{
    /**
     * Keeps the message in hand with this worker for at least `$seconds` from
     * now. It never makes the time shorter.
     *
     * @throws InvalidArgumentException when `$seconds` is less than 1
     */
    public function extend(int $seconds): void;
}
