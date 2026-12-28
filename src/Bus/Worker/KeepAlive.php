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

use Closure;
use Middag\Framework\Bus\Context\FirstDispatchStamp;
use Middag\Framework\Bus\DeliveryPolicies;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;

/**
 * Sets the alarm by which a worker keeps the message in its hands, so that work
 * that takes long is not given to another worker meanwhile.
 *
 * The alarm starts with the message and stops with it. Work shorter than one
 * interval never sees it. It also stops when the total time of the type is over
 * ({@see DeliveryPolicies}), so work that hangs does not hold its message for
 * ever.
 *
 * @internal
 */
final class KeepAlive implements EventSubscriberInterface
{
    /** The seconds between two renewals. */
    public const int INTERVAL = 60;

    private int $inHand = 0;

    private int $until = 0;

    /**
     * @param Closure(int): void $alarm asks for a signal at each so many seconds; 0 stops it
     */
    public function __construct(
        private readonly Closure $alarm,
        private readonly DeliveryPolicies $policies = new DeliveryPolicies(),
    ) {}

    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $from = $envelope->last(FirstDispatchStamp::class)?->at() ?? time();
        $this->until = max($this->until, $from + $this->policies->of($envelope->getMessage())->deadlineSeconds);

        if (++$this->inHand === 1) {
            ($this->alarm)(self::INTERVAL);
        }
    }

    public function onEnd(): void
    {
        $this->inHand = max(0, $this->inHand - 1);

        if ($this->inHand === 0) {
            $this->until = 0;
            ($this->alarm)(0);
        }
    }

    /**
     * Whether the message may still be kept, asked at each signal. When it may
     * not, there is no other signal.
     */
    public function goesOn(): bool
    {
        if (time() < $this->until) {
            return true;
        }

        ($this->alarm)(0);

        return false;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After DeliveryListener (200), which says when the total time started.
            WorkerMessageReceivedEvent::class => 'onReceived',
            WorkerMessageHandledEvent::class => 'onEnd',
            WorkerMessageFailedEvent::class => 'onEnd',
        ];
    }
}
