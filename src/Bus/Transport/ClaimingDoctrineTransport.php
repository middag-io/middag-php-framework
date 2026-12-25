<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Transport;

use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * The bridge's transport over a {@see ClaimingConnection}: each message it
 * delivers carries its {@see DeliveryClaim}.
 *
 * @internal
 */
final class ClaimingDoctrineTransport extends DoctrineTransport
{
    public function __construct(private readonly ClaimingConnection $connection, SerializerInterface $serializer)
    {
        parent::__construct($connection, $serializer);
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
}
