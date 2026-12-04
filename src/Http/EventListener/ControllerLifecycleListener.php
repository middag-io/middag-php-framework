<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\EventListener;

use Middag\Framework\Http\Contract\RequestHandlingInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Hands the dispatched request to the controller on `kernel.controller`
 * (priority 40, after the access gate and the route middleware).
 *
 * It calls `setRequest()` only. The generic controller base answers with its
 * `initializeRequest()` hook; the generic contract has no `preHandle()`, which
 * a host adapter calls from its own listener below the reserved range.
 *
 * @api
 */
#[AsEventListener(event: KernelEvents::CONTROLLER, priority: 40)]
final class ControllerLifecycleListener
{
    public function __invoke(ControllerEvent $event): void
    {
        $controller = $event->getController();

        $instance = match (true) {
            is_array($controller) => $controller[0],
            is_object($controller) => $controller,
            default => null,
        };

        if ($instance instanceof RequestHandlingInterface) {
            $instance->setRequest($event->getRequest());
        }
    }
}
