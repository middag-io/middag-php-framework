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

use Middag\Framework\Bus\Context\FirstDispatchStamp;
use Middag\Framework\Bus\DeliveryPolicies;
use Middag\Framework\Bus\Enum\OnLost;
use Middag\Framework\Bus\MessageBusFactory;
use Middag\Framework\Bus\Transport\DeliveryClaim;
use Middag\Framework\Bus\Worker\DeliveryDeadlineException;
use Middag\Framework\Bus\Worker\HeldDeliveryException;
use Middag\Framework\Bus\Worker\LostDeliveryException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\RejectRedeliveredMessageException;
use Symfony\Component\Messenger\Middleware\RejectRedeliveredMessageMiddleware;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Throwable;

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
 * The type decides what comes next ({@see DeliveryPolicies}). One that declares
 * {@see OnLost::Hold} has no other attempt: the message goes to the failure
 * transport and waits for a person. Work whose total time is over, counted from
 * its {@see FirstDispatchStamp}, goes there too, and does not start.
 *
 * A message read from a failure transport is left alone: a person repeated it,
 * knowing that the work may have run, and that transport keeps a message until
 * it works or somebody removes it.
 *
 * Only the container uses it: there every queue has a failure transport.
 * {@see MessageBusFactory} knows no retry and no failure transport, so without
 * them this exception would remove the message.
 *
 * @internal
 */
final class RejectLostDeliveryMiddleware extends RejectRedeliveredMessageMiddleware
{
    public function __construct(
        private readonly DeliveryPolicies $policies = new DeliveryPolicies(),
        private readonly ?ClockInterface $clock = null,
    ) {}

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (!$envelope->last(ReceivedStamp::class) instanceof ReceivedStamp || $envelope->last(SentToFailureTransportStamp::class) instanceof SentToFailureTransportStamp) {
            return parent::handle($envelope, $stack);
        }

        $policy = $this->policies->of($envelope->getMessage());
        $lost = $this->wasLost($envelope);

        if ($lost instanceof Throwable && $policy->onLost === OnLost::Hold) {
            throw new HeldDeliveryException();
        }

        $first = $envelope->last(FirstDispatchStamp::class);

        if ($first instanceof FirstDispatchStamp && $policy->isPastDeadline($first->at(), $this->clock?->now()->getTimestamp() ?? time())) {
            throw new DeliveryDeadlineException($policy->deadlineSeconds);
        }

        if ($lost instanceof Throwable) {
            throw $lost;
        }

        return $stack->next()->handle($envelope, $stack);
    }

    /**
     * What says that another worker had this delivery and did not finish it:
     * our claim of a `doctrine://` row, or Symfony's own check for AMQP.
     */
    private function wasLost(Envelope $envelope): ?Throwable
    {
        if ($envelope->last(DeliveryClaim::class)?->redelivered === true) {
            return new LostDeliveryException();
        }

        try {
            parent::handle($envelope, new StackMiddleware());
        } catch (RejectRedeliveredMessageException $rejectRedeliveredMessageException) {
            return $rejectRedeliveredMessageException;
        }

        return null;
    }
}
