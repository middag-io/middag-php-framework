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

use Middag\Framework\Bus\Attribute\RecurringCommand;
use Middag\Framework\Bus\Contract\CommandInterface;

/**
 * Joins the schedule `component`, which a component provider already owns.
 *
 * @internal
 */
#[RecurringCommand(every: 30, schedule: 'component')]
final class NightlyComponentCommand implements CommandInterface
{
    use PayloadlessCommand;
}
