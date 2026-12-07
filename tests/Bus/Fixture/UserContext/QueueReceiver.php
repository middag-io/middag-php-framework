<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\UserContext;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * A receiver that yields each queued envelope once, as a broker or the
 * Doctrine transport hide a message in flight until it is acknowledged. The
 * in-memory transport yields an unacknowledged message again, and a worker
 * that fetches again before it flushes a batch (Symfony 8.2) would hand it to
 * the batch handler twice.
 *
 * @internal
 */
final class QueueReceiver implements ReceiverInterface
{
    /** @var list<Envelope> */
    public array $acked = [];

    /** @var list<Envelope> */
    private array $queue;

    public function __construct(Envelope ...$envelopes)
    {
        $this->queue = array_values($envelopes);
    }

    /**
     * @return list<Envelope>
     */
    public function get(): iterable
    {
        $next = array_shift($this->queue);

        return $next instanceof Envelope ? [$next] : [];
    }

    public function ack(Envelope $envelope): void
    {
        $this->acked[] = $envelope;
    }

    public function reject(Envelope $envelope): void {}
}
