<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\FailureStore;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The reference durable failure transport: one row per send, removed by
 * `ack()` or `reject()` of the envelope that carries its id.
 *
 * @internal
 */
final readonly class ArrayFailureTransport implements TransportInterface, ListableReceiverInterface, MessageCountAwareInterface
{
    public function __construct(private ArrayFailureStore $store) {}

    public function send(Envelope $envelope): Envelope
    {
        $id = $this->store->nextId++;
        $this->store->rows[$id] = $envelope->withoutAll(TransportMessageIdStamp::class);

        return $envelope->with(new TransportMessageIdStamp($id));
    }

    public function get(): iterable
    {
        return $this->all();
    }

    public function ack(Envelope $envelope): void
    {
        $this->delete($envelope);
    }

    public function reject(Envelope $envelope): void
    {
        $this->delete($envelope);
    }

    public function all(?int $limit = null): iterable
    {
        $rows = null === $limit ? $this->store->rows : \array_slice($this->store->rows, 0, $limit, true);

        foreach ($rows as $id => $envelope) {
            yield $envelope->with(new TransportMessageIdStamp($id));
        }
    }

    public function find(mixed $id): ?Envelope
    {
        $id = is_numeric($id) ? (int) $id : 0;

        return isset($this->store->rows[$id]) ? $this->store->rows[$id]->with(new TransportMessageIdStamp($id)) : null;
    }

    public function getMessageCount(): int
    {
        return \count($this->store->rows);
    }

    private function delete(Envelope $envelope): void
    {
        $id = $envelope->last(TransportMessageIdStamp::class)?->getId();

        if (is_numeric($id)) {
            unset($this->store->rows[(int) $id]);
        }
    }
}
