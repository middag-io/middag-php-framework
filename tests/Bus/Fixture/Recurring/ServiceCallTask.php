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
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Service calls on a schedule: the schedule carries a call, not a command.
 *
 * @internal
 */
#[AsCronTask('0 3 * * *', schedule: 'tasks')]
final class ServiceCallTask
{
    public function __invoke(): void
    {
        HandlerLog::record('cron-task');
    }

    #[AsPeriodicTask(frequency: '1 hour', schedule: 'tasks')]
    public function tick(): void
    {
        HandlerLog::record('periodic-task');
    }
}
