<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Schedule\App\src;

use Middag\Framework\Bus\Attribute\RecurringCommand;

#[RecurringCommand(cron: '30 1 * * *', timezone: 'America/New_York', schedule: 'local_early')]
final class LocalEarly {}
