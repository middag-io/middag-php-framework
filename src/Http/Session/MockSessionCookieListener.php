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
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Carries the mock session between requests through its cookie, as Symfony's
 * `AbstractSessionListener` does for a session storage that sends no cookie
 * itself, so a test that replays the cookies of a response (as Symfony's test
 * client does) sees the previous session: `hasPreviousSession()` is true, and
 * the flash and the validation errors of a redirect reach the next request.
 *
 * Registered only with the mock session storage (the `test` environment or
 * the `mock_storage` option); a native or host session sends its own cookie.
 *
 * - `kernel.request` (126, after the session listener at 128 and before the
 *   flash listener at 120): the id of the session cookie becomes the id of the
 *   session that has not started yet.
 * - `kernel.response` (-1002, after the save at -1001): a session that holds
 *   data and whose id differs from the request cookie sets the cookie; a
 *   request cookie of a session left empty is cleared.
 *
 * @internal
 */
final readonly class MockSessionCookieListener
{
    public function __construct(
        private SessionInterface $session,
    ) {}

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 126)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || $this->session->isStarted()) {
            return;
        }

        $id = $event->getRequest()->cookies->get($this->session->getName());

        if (\is_string($id) && '' !== $id) {
            $this->session->setId($id);
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -1002)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $name = $this->session->getName();
        $id = $this->session->getId();
        $requestId = $event->getRequest()->cookies->get($name);
        $empty = $this->session instanceof Session ? $this->session->isEmpty() : [] === $this->session->all();

        if (\is_string($requestId) && '' !== $requestId && $empty) {
            $event->getResponse()->headers->clearCookie($name);

            return;
        }

        if ('' !== $id && $id !== $requestId && !$empty) {
            $event->getResponse()->headers->setCookie(Cookie::create($name, $id));
        }
    }
}
