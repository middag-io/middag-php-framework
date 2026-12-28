<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Worker;

use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/**
 * Gives a message back to its failure transport when somebody repeats it and
 * it fails for good (FW-008, Deliberate exceptions).
 *
 * Symfony removes it there: once the retries of the failure transport are
 * spent, and at the first failure that is not tried again, such as a refused
 * value. The record of what failed went away with the attempt to fix it. Here
 * it leaves that transport only when it works or when a person removes it.
 *
 * It comes back with the wait of its retry strategy, so a worker that reads the
 * failure transport does not run the same message without a pause.
 *
 * It runs after {@see SendFailedMessageToFailureTransportListener}, for the
 * messages which that one sends nowhere, and before the worker removes the copy
 * that failed.
 *
 * @internal
 */
final readonly class FailedMessageKeeper implements EventSubscriberInterface
{
    /** How many attempts a message keeps the record of. */
    private const int HISTORY = 10;

    /**
     * @param ContainerInterface    $transports the senders, by transport name
     * @param ContainerInterface    $strategies the retry strategies, by transport name
     * @param array<string, string> $failsTo    each failure transport, and the one its own failures go to
     */
    public function __construct(
        private ContainerInterface $transports,
        private ContainerInterface $strategies,
        private array $failsTo,
    ) {}

    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        $name = $event->getReceiverName();

        if ($event->willRetry() || !isset($this->failsTo[$name])) {
            return;
        }

        $envelope = $event->getEnvelope();

        if ($this->failsTo[$name] !== $name && $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName() !== $name) {
            // Symfony's listener already sent it to the next failure transport.
            return;
        }

        $strategy = $this->strategies->has($name) ? $this->strategies->get($name) : null;
        $wait = $strategy instanceof RetryStrategyInterface ? $strategy->getWaitingTime($envelope, $event->getThrowable()) : TransportOptions::RETRY_WAITS[0];
        $attempts = [...$envelope->all(RedeliveryStamp::class), new RedeliveryStamp(RedeliveryStamp::getRetryCountFromEnvelope($envelope) + 1)];

        $sender = $this->transports->get($name);
        \assert($sender instanceof SenderInterface);

        $sender->send($envelope
            ->withoutAll(DelayStamp::class)
            ->withoutAll(RedeliveryStamp::class)
            ->with(new DelayStamp($wait), ...\array_slice($attempts, -self::HISTORY)));
    }

    public static function getSubscribedEvents(): array
    {
        // After Symfony's listener of the failure transport (-100).
        return [WorkerMessageFailedEvent::class => ['onMessageFailed', -110]];
    }
}
