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
 * `AbstractSessionListener`, on every request type. Symfony skips a
 * sub-request, because whoever creates one copies the session; on a host, a
 * guest plugin's request is new and not a copy of the main one (FW-016), so
 * the plugin's `Session` is attached there too. A host that already set its
 * own session on the request wins. The `Session` opens its storage on first
 * use, so this listener never starts a session.
 *
 * When the host's storage is given and says no host session is open (a web
 * service call, a CLI), the session is not attached: nothing can start or save
 * it in that request.
 *
 * @api
 */
final readonly class RequestSessionListener
{
    /**
     * @internal only the kernel builds it
     */
    public function __construct(
        private SessionInterface $session,
        private ?HostSessionStorage $hostSession = null,
    ) {}

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 128)]
    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if ($request->hasSession()) {
            return;
        }

        if ($this->hostSession instanceof HostSessionStorage && !$this->hostSession->hostSessionActive()) {
            return;
        }

        $request->setSession($this->session);
    }
}
