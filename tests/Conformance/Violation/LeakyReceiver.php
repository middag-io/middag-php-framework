<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Bus\Context\FirstDispatchStamp;
use Middag\Framework\Tests\Fixture\HostQueue\ArrayHostQueue;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * A host receiver that never removes a row, whatever the Worker settles, and
 * loses the instant of the first dispatch.
 *
 * @internal
 */
final readonly class LeakyReceiver implements TransportInterface
{
    public function __construct(public ArrayHostQueue $queue) {}

    public function get(): iterable
    {
        return array_map(static fn (Envelope $envelope): Envelope => $envelope->withoutAll(FirstDispatchStamp::class), $this->queue->get());
    }

    public function ack(Envelope $envelope): void {}

    public function reject(Envelope $envelope): void {}

    public function send(Envelope $envelope): Envelope
    {
        return $this->queue->send($envelope);
    }
}
