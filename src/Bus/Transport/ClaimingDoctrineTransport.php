<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Transport;

use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Middag\Framework\Privacy\StoredMessage;
use Middag\Framework\Privacy\StoredMessageState;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Throwable;

/**
 * The bridge's transport over a {@see ClaimingConnection}: each message it
 * delivers carries its {@see DeliveryClaim}.
 *
 * @internal
 */
final class ClaimingDoctrineTransport extends DoctrineTransport
{
    public function __construct(private readonly ClaimingConnection $connection, private readonly SerializerInterface $messages)
    {
        parent::__construct($connection, $messages);
    }

    /**
     * @param int $fetchSize passed by symfony/messenger from 8.1
     */
    public function get(int $fetchSize = 1): iterable
    {
        $delivered = [];

        foreach (parent::get(...\func_get_args()) as $envelope) {
            $claim = $this->connection->claimOf((string) $envelope->last(TransportMessageIdStamp::class)?->getId());
            $delivered[] = $claim instanceof DeliveryClaim ? $envelope->with($claim) : $envelope;
        }

        return $delivered;
    }

    /**
     * A worker sends the retry of a message, or its copy for the failure
     * transport, before it rejects it. When another worker holds the message by
     * then, that one decides, and nothing is sent.
     */
    public function send(Envelope $envelope): Envelope
    {
        $claim = $envelope->last(DeliveryClaim::class);

        return $claim instanceof DeliveryClaim && !$this->connection->holds($claim) ? $envelope : parent::send($envelope);
    }

    /**
     * The table and the queue in it.
     */
    public function queue(): string
    {
        return $this->connection->queue();
    }

    /**
     * Every row of the queue, or the ones after a row, for who asks whose data it
     * has. It delivers none.
     *
     * @param string $name the name of the transport, which begins the id of each message
     *
     * @return Generator<int, StoredMessage>
     */
    public function stored(string $name, bool $failed, ?string $after = null): Generator
    {
        foreach ($this->connection->stored($after ?? '0') as $row) {
            yield new StoredMessage(
                $name . ':' . $row['id'],
                $this->open($row['body'], $row['headers']),
                new DateTimeImmutable($row['created_at'], new DateTimeZone('UTC')),
                match (true) {
                    !$failed => StoredMessageState::Queued,
                    $row['delivered'] => StoredMessageState::Retrying,
                    default => StoredMessageState::Failed,
                },
                fn (): ?bool => $this->connection->removeStored($row['id']),
            );
        }
    }

    private function open(string $body, string $headers): ?Envelope
    {
        try {
            return $this->messages->decode(['body' => $body, 'headers' => json_decode($headers, true, 512, JSON_THROW_ON_ERROR)]);
        } catch (Throwable) {
            return null;
        }
    }
}
