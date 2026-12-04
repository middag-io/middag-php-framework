<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture;

use Middag\Framework\Bus\Contract\CommandInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Names a transport that no test configures.
 *
 * @internal
 */
#[AsMessage('nowhere')]
final readonly class UnknownTransportMessage implements CommandInterface
{
    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new self();
    }
}
