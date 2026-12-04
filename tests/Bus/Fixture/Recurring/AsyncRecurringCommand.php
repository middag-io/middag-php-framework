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
 * A recurring command that is redispatched through the `async` transport.
 *
 * @internal
 */
#[RecurringCommand(every: 60, schedule: 'queued', transports: 'async')]
final class AsyncRecurringCommand implements CommandInterface
{
    use PayloadlessCommand;
}
