<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\HostQueue;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * The receiver of a host task that carries one envelope: it yields the
 * envelope once and remembers whether the Worker acked or rejected it.
 *
 * @internal
 */
final class SingleEnvelopeReceiver implements ReceiverInterface
{
    private bool $yielded = false;

    private bool $settled = false;

    public function __construct(private readonly Envelope $envelope) {}

    /**
     * @return list<Envelope>
     */
    public function get(): iterable
    {
        if ($this->yielded) {
            return [];
        }

        $this->yielded = true;

        return [$this->envelope];
    }

    public function ack(Envelope $envelope): void
    {
        $this->settled = true;
    }

    public function reject(Envelope $envelope): void
    {
        $this->settled = true;
    }

    public function settled(): bool
    {
        return $this->settled;
    }
}
