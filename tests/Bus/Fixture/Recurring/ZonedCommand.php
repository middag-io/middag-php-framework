<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\Recurring;

use Middag\Framework\Bus\Attribute\RecurringCommand;
use Middag\Framework\Bus\Contract\CommandInterface;

/**
 * A cron with a zone of its own, one with none, and an interval that starts at
 * an hour with no zone.
 *
 * @internal
 */
#[RecurringCommand(cron: '0 3 * * *', timezone: 'Europe/Paris', schedule: 'zones')]
#[RecurringCommand(cron: '0 3 * * *', schedule: 'zones')]
#[RecurringCommand(every: '1 day', from: '2026-07-01 05:00', schedule: 'zones')]
final class ZonedCommand implements CommandInterface
{
    use PayloadlessCommand;
}
