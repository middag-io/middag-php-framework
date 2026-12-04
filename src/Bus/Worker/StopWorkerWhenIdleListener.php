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

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/**
 * Stops the worker as soon as a round finds nothing to handle, so one call
 * drains the receivers and returns (FW-008, The worker).
 *
 * Symfony has no stop on an empty queue. This uses the official extension point,
 * {@see WorkerRunningEvent::isWorkerIdle()}, and nothing else: the worker checks
 * its stop flag right after that event and skips its sleep. The time limit is
 * not handled here, `Worker::run()` has its own option.
 *
 * @api
 */
final class StopWorkerWhenIdleListener implements EventSubscriberInterface
{
    public function onWorkerRunning(WorkerRunningEvent $event): void
    {
        if ($event->isWorkerIdle()) {
            $event->getWorker()->stop();
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerRunningEvent::class => 'onWorkerRunning'];
    }
}
