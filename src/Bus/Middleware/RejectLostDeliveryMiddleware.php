<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Middleware;

use Middag\Framework\Bus\MessageBusFactory;
use Middag\Framework\Bus\Transport\DeliveryClaim;
use Middag\Framework\Bus\Worker\LostDeliveryException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\RejectRedeliveredMessageMiddleware;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;

/**
 * Symfony's {@see RejectRedeliveredMessageMiddleware}, for `doctrine://` too
 * (FW-008, Deliberate exceptions).
 *
 * Symfony's class stops a message that AMQP delivers again, so that the worker
 * runs the retry logic for the attempt that was lost. The Doctrine transport
 * delivers again as well, after its `redeliver_timeout`, and there the message
 * went to its handler with no attempt counted: one that brings the worker down
 * came back for ever. Here it is a failed attempt, with the retries, the delay
 * and the failure transport of any other.
 *
 * A message read from a failure transport is left alone, because a failure
 * there removes it, and that transport keeps a message until somebody retries or
 * removes it.
 *
 * Only the container uses it: there every queue has a failure transport.
 * {@see MessageBusFactory} knows no retry and no failure transport, so without
 * them this exception would remove the message.
 *
 * @internal
 */
final class RejectLostDeliveryMiddleware extends RejectRedeliveredMessageMiddleware
{
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if ($envelope->last(DeliveryClaim::class)?->redelivered === true && !$envelope->last(SentToFailureTransportStamp::class) instanceof SentToFailureTransportStamp) {
            throw new LostDeliveryException();
        }

        return parent::handle($envelope, $stack);
    }
}
