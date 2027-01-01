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

use Middag\Framework\Bus\Context\UserContextStamp;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;

/**
 * In whose name the work that has just failed was done, while its failure is
 * told: the listeners of the failure run after the handling, when nobody acts any
 * more, and their lines are the ones that somebody looks for.
 *
 * Only the log asks it. A message that one of those listeners sends is still
 * sent by nobody, as before.
 *
 * @internal
 */
final class FailedWork implements EventSubscriberInterface
{
    private ?UserContextStamp $user = null;

    /**
     * Null when no failure is being told; a context with no user when the work had none.
     */
    public function user(): ?UserContextStamp
    {
        return $this->user;
    }

    public function begin(WorkerMessageFailedEvent $event): void
    {
        $this->user = $event->getEnvelope()->last(UserContextStamp::class) ?? new UserContextStamp(null);
    }

    public function end(): void
    {
        $this->user = null;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Right after the id of the request (1024), before every listener that writes.
            WorkerMessageFailedEvent::class => [['begin', 1023], ['end', -2048]],
            // A listener that threw left the first one without its end.
            WorkerMessageReceivedEvent::class => ['end', 2048],
            WorkerRunningEvent::class => ['end', 2048],
            WorkerStoppedEvent::class => ['end', 2048],
        ];
    }
}
