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

use Middag\Framework\Bus\Command\CommandSerializer;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * A host queue, as a Moodle or WordPress adapter has one: rows of plain
 * primitives written through {@see CommandSerializer}, a due time per row, and
 * a receiver that follows the Host contract (FW-008): it yields due rows and
 * nothing else, removes a row on `ack()` and on `reject()`, and rejects an
 * undecodable row itself, logging it with the transport name and the row id.
 *
 * It is the host transport: the retry listener sends to it with `DelayStamp`.
 *
 * @internal
 */
final class ArrayHostQueue implements TransportInterface
{
    public bool $failSends = false;

    /** @var array<int, array{encoded: array<string, mixed>, availableAt: float, delivered: bool}> */
    private array $rows = [];

    private int $nextId = 1;

    private readonly CommandSerializer $serializer;

    public function __construct(
        private readonly string $name = 'host',
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->serializer = new CommandSerializer();
    }

    /**
     * @return list<Envelope>
     */
    public function get(): iterable
    {
        $due = [];
        $now = microtime(true);

        foreach ($this->rows as $id => $row) {
            if ($row['delivered'] || $row['availableAt'] > $now) {
                continue;
            }

            try {
                $envelope = $this->serializer->decode($row['encoded']);
            } catch (MessageDecodingFailedException $e) {
                // An undecodable row never leaves get(): it is rejected here and
                // logged with the transport name and the row id.
                $this->logger?->error(sprintf('Transport "%s": row %d cannot be decoded and was rejected: %s', $this->name, $id, $e->getMessage()));
                unset($this->rows[$id]);

                continue;
            }

            $this->rows[$id]['delivered'] = true;
            $due[] = $envelope->with(new TransportMessageIdStamp($id));
        }

        return $due;
    }

    public function ack(Envelope $envelope): void
    {
        $this->remove($envelope);
    }

    public function reject(Envelope $envelope): void
    {
        $this->remove($envelope);
    }

    public function send(Envelope $envelope): Envelope
    {
        if ($this->failSends) {
            throw new RuntimeException('the host queue cannot be written');
        }

        $id = $this->nextId++;
        $delay = $envelope->last(DelayStamp::class)?->getDelay() ?? 0;

        $this->rows[$id] = [
            'encoded' => $this->serializer->encode($envelope),
            'availableAt' => microtime(true) + $delay / 1000,
            'delivered' => false,
        ];

        return $envelope->with(new TransportMessageIdStamp($id));
    }

    public function enqueue(Envelope $envelope, int $delayMs = 0): void
    {
        $this->send($envelope->with(new DelayStamp($delayMs)));
    }

    public function insertUndecodableRow(): void
    {
        $this->rows[$this->nextId++] = [
            'encoded' => ['body' => '{"value": truncated', 'headers' => ['type' => 'Not\A\Command']],
            'availableAt' => 0.0,
            'delivered' => false,
        ];
    }

    public function count(): int
    {
        return count($this->rows);
    }

    /**
     * @return list<Envelope> the decodable rows, due or not
     */
    public function envelopes(): array
    {
        $envelopes = [];

        foreach ($this->rows as $row) {
            try {
                $envelopes[] = $this->serializer->decode($row['encoded']);
            } catch (MessageDecodingFailedException) {
                // not an envelope
            }
        }

        return $envelopes;
    }

    private function remove(Envelope $envelope): void
    {
        $id = $envelope->last(TransportMessageIdStamp::class)?->getId();

        if (is_int($id)) {
            unset($this->rows[$id]);
        }
    }
}
