<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Worker\Fixture;

use Middag\Framework\Bus\Contract\CommandInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * A job on the "async" transport; its value tells the handler what to do.
 *
 * @internal
 */
#[AsMessage('async')]
final readonly class WorkerJob implements CommandInterface
{
    public function __construct(public string $value = '') {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return ['value' => $this->value];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new self((string) $payload['value']);
    }
}
