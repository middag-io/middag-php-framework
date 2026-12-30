<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Schedule;

use Closure;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;

/**
 * The turn of the process, and inside it the one of a run in a queue
 * ({@see QueuedTurns}). It is around the {@see RecurringTurnInterface} of the
 * container, the one of a host too.
 *
 * @internal
 */
final readonly class QueueAwareTurn implements RecurringTurnInterface
{
    public function __construct(private RecurringTurnInterface $turn, private QueuedTurns $queued) {}

    public function run(RecurringCommandDeclaration $declaration, Closure $work): bool
    {
        $ran = false;

        $this->turn->run($declaration, function () use ($declaration, $work, &$ran): void {
            $ran = $this->queued->run($declaration, $work);
        });

        return $ran;
    }
}
