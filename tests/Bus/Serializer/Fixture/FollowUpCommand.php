<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Serializer\Fixture;

use Middag\Framework\Bus\Contract\CommandInterface;

/**
 * What {@see FollowingHandler} dispatches once it succeeds.
 */
final readonly class FollowUpCommand implements CommandInterface
{
    public function __construct(public string $value = '') {}

    public function toPayload(): array
    {
        return ['value' => $this->value];
    }

    public static function fromPayload(array $payload): static
    {
        return new self((string) ($payload['value'] ?? ''));
    }
}
