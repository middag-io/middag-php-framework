<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\Recurring;

use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * A service call in the same schedule as {@see MixedScheduleCommand}.
 *
 * @internal
 */
#[AsCronTask('0 5 * * *', schedule: 'mixed')]
final class MixedScheduleTask
{
    public function __invoke(): void
    {
        HandlerLog::record('mixed-task');
    }
}
