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

use Middag\Framework\Http\Contract\ControllerInterface;
use Middag\Framework\Http\Contract\RequestHandlingInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use WeakMap;

/**
 * The controller lifecycle on `kernel.controller`:
 *
 * - at priority 96, after the access gate (128) and before the route middleware
 *   (64), a {@see ControllerInterface} gets the dispatched request
 *   (`setRequest()`) and then `preHandle()`, as the earlier kernel did. The
 *   gate decides login; a capability declared by `#[Auth]` reaches the
 *   controller through `setRequireCapabilities()`, and the controller base of
 *   a host checks it in `preHandle()`. A `preHandle()` that throws refuses the
 *   request before any route middleware, argument or action. The access lot
 *   moves the capability check into the gate and removes `preHandle()` from the
 *   generic contract and this call together;
 * - at priority 40, after the route middleware, any other
 *   {@see RequestHandlingInterface} gets `setRequest()`. A controller already
 *   handed the request at 96 is not handed it twice.
 *
 * On `kernel.finish_request` a controller that a sub-request handed a request
 * gets back the request it had before, so a shared controller service that a
 * sub-request reached keeps the parent request in the parent action.
 *
 * @api
 */
final class ControllerLifecycleListener
{
    /** @var WeakMap<RequestHandlingInterface, Request> the request each controller holds */
    private WeakMap $current;

    /** @var WeakMap<Request, array{RequestHandlingInterface, Request}> per request: the controller it reached and the request that controller held before */
    private WeakMap $previous;

    public function __construct()
    {
        $this->current = new WeakMap();
        $this->previous = new WeakMap();
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER, priority: 40)]
    public function __invoke(ControllerEvent $event): void
    {
        $instance = $this->instance($event->getController());

        if ($instance instanceof RequestHandlingInterface) {
            $this->hand($instance, $event);
        }
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER, priority: 96)]
    public function preHandle(ControllerEvent $event): void
    {
        $instance = $this->instance($event->getController());

        if (!$instance instanceof ControllerInterface) {
            return;
        }

        $this->hand($instance, $event);
        $instance->preHandle();
    }

    #[AsEventListener(event: KernelEvents::FINISH_REQUEST, priority: 0)]
    public function restore(FinishRequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!isset($this->previous[$request])) {
            return;
        }

        [$controller, $parent] = $this->previous[$request];
        unset($this->previous[$request]);

        if (($this->current[$controller] ?? null) === $request) {
            $this->current[$controller] = $parent;
            $controller->setRequest($parent);
        }
    }

    private function hand(RequestHandlingInterface $controller, ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $held = $this->current[$controller] ?? null;

        if ($held === $request) {
            return;
        }

        // Only a sub-request has a parent still running; a new main request
        // replaces the request of the one before.
        if ($held instanceof Request && !$event->isMainRequest()) {
            $this->previous[$request] = [$controller, $held];
        }

        $this->current[$controller] = $request;
        $controller->setRequest($request);
    }

    private function instance(mixed $controller): ?object
    {
        return match (true) {
            is_array($controller) && is_object($controller[0] ?? null) => $controller[0],
            is_object($controller) => $controller,
            default => null,
        };
    }
}
