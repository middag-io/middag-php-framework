<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\InternalEvents\App\src;

use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Contract\CommandInterface;
use Middag\Framework\Bus\Enum\OnLost;
use Symfony\Component\Messenger\Attribute\AsMessage;

/** The work of a listener that runs later, in the queue. */
#[AsMessage(transport: 'later')]
#[Delivery(onLost: OnLost::Repeat, deadlineSeconds: 3600)]
final readonly class Later implements CommandInterface
{
    public function __construct(public string $listener, public bool $fails) {}

    public function toPayload(): array
    {
        return ['listener' => $this->listener, 'fails' => $this->fails];
    }

    public static function fromPayload(array $payload): static
    {
        return new self($payload['listener'], $payload['fails']);
    }
}
