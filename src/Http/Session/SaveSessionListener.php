<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Session;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Saves the session at the end of the response (standalone composition only).
 *
 * It runs on `kernel.response` at priority -1001, after every other response
 * listener, as Symfony's own does, so a redirect never races the next request on
 * a session handler without locking. Host kernels do not register it: the host
 * owns the write and the close. An adapter whose storage persists on `save()`
 * registers its own listener.
 *
 * @api
 */
final readonly class SaveSessionListener
{
    /**
     * @internal only the kernel builds it
     */
    public function __construct(
        private SessionInterface $session,
    ) {}

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -1001)]
    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        if ($this->session->isStarted()) {
            $this->session->save();
        }
    }
}
