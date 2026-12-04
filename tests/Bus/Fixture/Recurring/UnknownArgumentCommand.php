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
 * @internal
 */
#[RecurringCommand(every: 60, arguments: ['nope' => 1], schedule: 'bad')]
final readonly class UnknownArgumentCommand implements CommandInterface
{
    use PayloadlessCommand;

    public function __construct(public int $known = 1) {}
}
