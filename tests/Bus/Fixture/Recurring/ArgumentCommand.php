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
#[RecurringCommand(every: 600, arguments: ['name' => 'sync', 'tags' => ['a', 'b']], schedule: 'args')]
final readonly class ArgumentCommand implements CommandInterface
{
    use PayloadlessCommand;

    /**
     * @param list<string> $tags
     */
    public function __construct(
        public string $name = '',
        public int $limit = 5,
        public array $tags = [],
    ) {}

    public static function fromPayload(array $payload): static
    {
        return new self();
    }
}
