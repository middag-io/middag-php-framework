<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Schedule;

use Middag\Framework\Exception\MiddagException;

/**
 * Who has the turn gives it back from inside, and the schedule did not run: its next
 * time is not covered. It goes through `RecurringTurnInterface::run()` as any failure
 * of the work does.
 *
 * @internal
 */
final class TurnWithoutRun extends MiddagException {}
