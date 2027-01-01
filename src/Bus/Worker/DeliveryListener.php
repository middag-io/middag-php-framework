<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Worker;

use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Context\FirstDispatchStamp;
use Middag\Framework\Bus\DeliveryPolicies;
use Middag\Framework\Bus\Middleware\RejectLostDeliveryMiddleware;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Exception\RejectRedeliveredMessageException;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Writes on a message when its total time starts, and says once which types
 * repeat without having declared it (FW-008, Delivery of each type).
 *
 * - **On the way out,** a message with no {@see FirstDispatchStamp} gets one.
 *   A delay that the sender asked for is a wait by choice, so the time starts
 *   after it.
 * - **On the way in,** a message with none, such as one of the scheduler, which
 *   nobody sends, gets one: its time starts at this reading. The stamp stays in the envelope
 *   that a retry sends again.
 * - **On a failure that is tried again,** a type that did not say what to do
 *   with a lost delivery ({@see Delivery}) is named in the log, once for each
 *   process.
 * - **On the last attempt, when it was lost,** the log says for each message
 *   that the work may have run, because nothing else will run it.
 *
 * {@see RejectLostDeliveryMiddleware} is who ends the work.
 *
 * @internal
 */
final class DeliveryListener implements EventSubscriberInterface
{
    /** @var array<class-string, true> the types already named in the log */
    private array $told = [];

    public function __construct(
        private readonly DeliveryPolicies $policies,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ClockInterface $clock = null,
    ) {}

    public function onSend(SendMessageToTransportsEvent $event): void
    {
        $envelope = $event->getEnvelope();

        if (!$envelope->last(FirstDispatchStamp::class) instanceof FirstDispatchStamp) {
            $wait = intdiv(max(0, $envelope->last(DelayStamp::class)?->getDelay() ?? 0), 1000);
            $event->setEnvelope($envelope->with(new FirstDispatchStamp($this->now() + $wait)));
        }
    }

    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        if (!$event->getEnvelope()->last(FirstDispatchStamp::class) instanceof FirstDispatchStamp) {
            $event->addStamps(new FirstDispatchStamp($this->now()));
        }
    }

    public function onFailed(WorkerMessageFailedEvent $event): void
    {
        $class = $event->getEnvelope()->getMessage()::class;

        if (!$event->willRetry() && ($event->getThrowable() instanceof LostDeliveryException || $event->getThrowable() instanceof RejectRedeliveredMessageException)) {
            $this->logger?->warning(
                'The last delivery of {class} on transport {transport} was lost, and it does not run again by itself; the work may have run. Check the effect before you repeat it.'
                    . ($this->policies->of($class)->onLostDeclared ? '' : ' The type does not say what to do with a lost delivery: declare it with #[Delivery].'),
                ['class' => $class, 'transport' => $event->getReceiverName()],
            );

            return;
        }

        if (!$event->willRetry() || isset($this->told[$class]) || $this->policies->of($class)->onLostDeclared) {
            return;
        }

        $this->told[$class] = true;
        $this->logger?->warning(
            $event->getThrowable() instanceof LostDeliveryException
                ? 'A delivery of {class} on transport {transport} was lost and runs again; the work may have run. The type does not say what to do: declare it with #[Delivery].'
                : 'Work of type {class} failed on transport {transport} and runs again. The type does not say what to do with a lost delivery: declare it with #[Delivery].',
            ['class' => $class, 'transport' => $event->getReceiverName()],
        );
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SendMessageToTransportsEvent::class => 'onSend',
            // Before any other listener, which then sees the instant.
            WorkerMessageReceivedEvent::class => ['onReceived', 200],
            // After SendFailedMessageForRetryListener (100), which decides the retry.
            WorkerMessageFailedEvent::class => ['onFailed', 50],
        ];
    }

    private function now(): int
    {
        return $this->clock?->now()->getTimestamp() ?? time();
    }
}
