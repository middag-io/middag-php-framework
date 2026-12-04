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

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Throwable;

/**
 * Refuses a request from a `kernel.controller` listener.
 *
 * A listener on `kernel.controller` cannot return a response. This replaces the
 * controller by a closure with no parameters that returns the refusal, so the
 * argument resolver reads that closure and the original action's arguments are
 * never resolved, and stops the propagation so later `kernel.controller`
 * listeners do not run. No attributes are passed: Symfony recomputes them from
 * the closure, which has none.
 *
 * @api
 */
final class RefuseController
{
    private function __construct() {}

    /**
     * Refuses by failing: the replacement controller throws `$failure` when it
     * is called, instead of the listener throwing it. An exception thrown from
     * `kernel.controller` makes Symfony 8.x read the attributes of the original
     * handler for its exception event, and a closure that carries an attribute
     * which cannot target a function (`#[Auth]`, `#[Middleware]`) then dies in
     * `ReflectionAttribute::newInstance()` with an `Error` instead of the
     * `LogicException` that explains the refusal.
     */
    public static function fail(ControllerEvent $event, Throwable $failure): void
    {
        $event->setController(static fn (): never => throw $failure);
        $event->stopPropagation();
    }

    public static function apply(ControllerEvent $event, Response $response): void
    {
        $event->setController(static fn (): Response => $response);
        $event->stopPropagation();
    }
}
