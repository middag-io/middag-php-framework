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

use Middag\Framework\Kernel\Bootstrap\MaintenanceStop;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;

/**
 * Stops a worker that a maintenance finds running: it finishes the message it
 * has and takes no other. A message that arrives during the one second an idle
 * worker sleeps may still be taken.
 *
 * @internal
 */
final readonly class StopWorkerOnMaintenanceListener implements EventSubscriberInterface
{
    public function __construct(private MaintenanceStop $stop) {}

    public function onWorker(WorkerRunningEvent|WorkerStartedEvent $event): void
    {
        if ($this->stop->active()) {
            $event->getWorker()->stop();
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerStartedEvent::class => 'onWorker', WorkerRunningEvent::class => 'onWorker'];
    }
}
