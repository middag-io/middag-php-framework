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

use Middag\Framework\Http\Response\ErrorEnvelope;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Marks every dispatched request with the kernel's debug flag
 * (the `kernel.debug` parameter), first on `kernel.request`, so the controller
 * helpers that build an error envelope (`errorResponse()`) add `debug` only
 * when the kernel runs with debug on. The request attributes stay exactly
 * those the router sets.
 *
 * @internal
 */
final readonly class DebugMarkListener
{
    public function __construct(
        private bool $debug = false,
    ) {}

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 512)]
    public function __invoke(RequestEvent $event): void
    {
        ErrorEnvelope::markDebug($event->getRequest(), $this->debug);
    }
}
