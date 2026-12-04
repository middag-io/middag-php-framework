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
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Records every recurring command that reaches a handler.
 *
 * @internal
 */
final class RecurringHandler
{
    #[AsMessageHandler]
    public function nightly(NightlyCommand $command): void
    {
        HandlerLog::record('nightly');
    }

    #[AsMessageHandler]
    public function hourly(HourlyCommand $command): void
    {
        HandlerLog::record('hourly');
    }

    #[AsMessageHandler]
    public function mixed(MixedScheduleCommand $command): void
    {
        HandlerLog::record('mixed-command');
    }
}
