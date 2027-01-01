<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Contract;

use Middag\Framework\Bus\Schedule\QueuedTurns;

/**
 * Where the turn of a recurring command is kept while its run waits in a queue
 * or runs on a worker (FW-008, Scheduler). The lock of a process cannot say it:
 * who sent the run ends before the run does.
 *
 * It keeps one short text for each declaration, and {@see QueuedTurns} writes
 * and reads it. Every process of the application reads the same, with no copy
 * in memory that another process does not see. An application whose container
 * has this service has the rule; without it, a run that goes to a queue is out
 * of its turn as soon as it is sent.
 *
 * @api
 */
interface RecurringTurnStoreInterface
{
    /**
     * What is kept for `$id` now, or null.
     *
     * @param string $id the id of a declaration: 8 hexadecimal digits
     */
    public function get(string $id): ?string;

    /**
     * Puts `$to` in the place of `$from`, in one step: when what is kept is no
     * longer `$from`, nothing changes. Null is "nothing kept", on both sides.
     *
     * @return bool whether it changed
     */
    public function swap(string $id, ?string $from, ?string $to): bool;
}
