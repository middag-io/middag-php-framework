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
 * Joins the schedule `plugin`, which a plugin provider already owns.
 *
 * @internal
 */
#[RecurringCommand(every: 30, schedule: 'plugin')]
final class NightlyPluginCommand implements CommandInterface
{
    use PayloadlessCommand;
}
