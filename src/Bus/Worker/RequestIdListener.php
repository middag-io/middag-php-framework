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

use Middag\Framework\Bus\Context\RequestIdStamp;
use Middag\Framework\Logging\WorkInHand;
use Middag\Framework\Observability\RequestId;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;

/**
 * Takes the id of the request to the queue and back (FW-008, The id of the request).
 *
 * - **On the way out,** a message sent while there is an id gets a {@see RequestIdStamp}.
 * - **On the way in,** the id of the message is the one of the process until the
 *   worker goes on, so the lines about its failure have it too. A message with
 *   none, as one sent by a command, gets one of its own, and its retries keep it.
 * - **While it is in hand,** {@see WorkInHand} says that the work came by the queue
 *   or by a schedule.
 * - **After it,** the id of before is back: a worker can run inside a request.
 *
 * @internal
 */
final class RequestIdListener implements EventSubscriberInterface
{
    /** @var null|array{null|string, null|string} what was there before the first message, while the worker is in one */
    private ?array $before = null;

    public function __construct(
        private readonly RequestId $requestId,
        private readonly WorkInHand $work = new WorkInHand(),
    ) {}

    public function onSend(SendMessageToTransportsEvent $event): void
    {
        $id = $this->requestId->current();

        if ($id !== null && !$event->getEnvelope()->last(RequestIdStamp::class) instanceof RequestIdStamp) {
            $event->setEnvelope($event->getEnvelope()->with(new RequestIdStamp($id)));
        }
    }

    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $stamp = $event->getEnvelope()->last(RequestIdStamp::class);

        if (!$stamp instanceof RequestIdStamp) {
            $stamp = new RequestIdStamp(RequestId::generate());
            $event->addStamps($stamp);
        }

        $this->before ??= [$this->requestId->current(), $this->requestId->external()];
        $this->requestId->set($stamp->id());
        $this->work->origin = $event->getEnvelope()->last(ScheduledStamp::class) instanceof ScheduledStamp ? 'cron' : 'task';
    }

    /**
     * A batch ends its messages together, long after each one was received.
     */
    public function onEnd(WorkerMessageFailedEvent|WorkerMessageHandledEvent $event): void
    {
        $stamp = $event->getEnvelope()->last(RequestIdStamp::class);

        if ($stamp instanceof RequestIdStamp) {
            $this->before ??= [$this->requestId->current(), $this->requestId->external()];
            $this->requestId->set($stamp->id());
        }
    }

    public function restore(): void
    {
        if ($this->before !== null) {
            $this->requestId->set(...$this->before);
            $this->work->origin = null;
            $this->before = null;
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SendMessageToTransportsEvent::class => 'onSend',
            // Before any other listener, whose lines then have the id.
            WorkerMessageReceivedEvent::class => ['onReceived', 1024],
            WorkerMessageFailedEvent::class => ['onEnd', 1024],
            WorkerMessageHandledEvent::class => ['onEnd', 1024],
            // The worker writes its own line after the message is handled.
            WorkerRunningEvent::class => ['restore', 1024],
            WorkerStoppedEvent::class => ['restore', 1024],
        ];
    }
}
