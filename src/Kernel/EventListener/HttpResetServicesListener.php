<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Resets the `kernel.reset` services when an HTTP request ends.
 *
 * It runs on `kernel.terminate` at priority -1024, after every other
 * terminate listener, and calls `services_resetter->reset()`. A worker never
 * registers it: the worker resets between messages through Messenger.
 *
 * @internal
 */
final readonly class HttpResetServicesListener
{
    public function __construct(
        private ?ResetInterface $servicesResetter = null,
    ) {}

    #[AsEventListener(event: KernelEvents::TERMINATE, priority: -1024)]
    public function __invoke(): void
    {
        $this->servicesResetter?->reset();
    }
}
