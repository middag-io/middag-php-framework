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
use Stringable;

/**
 * @internal
 */
#[RecurringCommand(cron: '# 3 * * *', schedule: 'hashed')]
final class HashedCronCommand implements CommandInterface, Stringable
{
    use PayloadlessCommand;

    public function __toString(): string
    {
        return 'hashed';
    }
}
