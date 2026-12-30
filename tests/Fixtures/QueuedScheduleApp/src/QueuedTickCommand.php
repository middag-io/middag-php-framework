<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\QueuedScheduleApp\src;

use Middag\Framework\Bus\Attribute\RecurringCommand;
use Middag\Framework\Bus\Contract\CommandInterface;

/**
 * Due at each second, and handled by the worker of a queue.
 *
 * @internal
 */
#[RecurringCommand(every: 1, transports: 'async')]
final class QueuedTickCommand implements CommandInterface
{
    public function toPayload(): array
    {
        return [];
    }

    public static function fromPayload(array $payload): static
    {
        return new self();
    }
}
