<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use Middag\Framework\Bus\Schedule\CacheTurnStore;
use Middag\Framework\Bus\Schedule\ScheduleTurns;
use Middag\Framework\Runtime\ScheduleOptions;
use Psr\Clock\ClockInterface;

/**
 * Builds the turns of the schedules from the `schedule` option.
 *
 * @internal
 */
final class StandaloneSchedule
{
    public static function turns(ScheduleOptions $options, ClockInterface $clock, string $application): ScheduleTurns
    {
        return new ScheduleTurns($options->lock, $options->state, $clock, $application);
    }

    public static function queuedTurns(ScheduleOptions $options, string $application): CacheTurnStore
    {
        return new CacheTurnStore($options->lock, $options->state, $application);
    }
}
