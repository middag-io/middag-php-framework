<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Session;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Attaches the composition's `Session` to the request, so `$request->getSession()`
 * works.
 *
 * It runs on `kernel.request` at priority 128, the priority of Symfony's
 * `AbstractSessionListener`, on the main request only. A host that already set
 * its own session on the request wins. The `Session` opens its storage on first
 * use, so this listener never starts a session.
 *
 * @api
 */
final readonly class RequestSessionListener
{
    public function __construct(
        private SessionInterface $session,
    ) {}

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 128)]
    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if ($request->hasSession()) {
            return;
        }

        $request->setSession($this->session);
    }
}
