<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Queue\App\src;

use Middag\Framework\Bus\Contract\CommandInterface;

/** What each type of work of the cases carries: the id, and nothing else. */
abstract readonly class Work implements CommandInterface
{
    final public function __construct(public string $id) {}

    public function toPayload(): array
    {
        return ['id' => $this->id];
    }

    public static function fromPayload(array $payload): static
    {
        return new static($payload['id']);
    }
}
