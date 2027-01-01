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

use Closure;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Throwable;

/**
 * The turn of a recurring command: one run of each declaration at a time, in
 * every process, whoever starts it (FW-008, Scheduler).
 *
 * The scheduler of the host and a person who runs the command by hand ask the
 * same turn. It ends with the run, also when the run fails, and it does not
 * outlive for ever a process that died.
 *
 * A host whose lock does not answer, because the database has none for example,
 * runs the work: a guard that is missing does not stop a task. It decides the
 * same for its scheduler and for a person.
 *
 * @api
 */
interface RecurringTurnInterface
{
    /**
     * Runs `$work` with the turn of `$declaration`, and gives the turn back.
     *
     * @param Closure(): void $work
     *
     * @return bool false when another run has the turn: `$work` did not run, and does not wait
     *
     * @throws Throwable what `$work` throws, after the turn was given back
     */
    public function run(RecurringCommandDeclaration $declaration, Closure $work): bool;
}
