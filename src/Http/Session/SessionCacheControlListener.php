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

use DateTimeImmutable;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Marks a response that used the session as not cacheable by a shared cache.
 *
 * `NativeSessionStorage` switches off PHP's own cache headers, and in a
 * full-stack application Symfony's `AbstractSessionListener` compensates. This
 * is the framework's version, registered on every target (standalone, Moodle and
 * WordPress). It runs on `kernel.response` at priority -1000, main request only:
 *
 * - it reads `AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER`, always
 *   removes it from the response, and does nothing when it was set (the route
 *   that wants a cacheable response owns the consequences);
 * - it acts when the session was used, or when the request carries the
 *   attribute {@see self::CSRF_TOKEN_ATTRIBUTE}, which covers the hosts whose
 *   token does not come from the `Session` (the Moodle sesskey, the WordPress
 *   nonce);
 * - it then sets `private`, `max-age=0` and `must-revalidate`, and an `Expires`
 *   of now. `max-age` is 0 also when the response carried a longer one.
 *
 * The session counts as used when the request has one (`hasSession(true)`) and
 * `getUsageIndex() > 0` for a `Session`, `isStarted()` otherwise. Reference:
 * Symfony's `AbstractSessionListenerTest`.
 *
 * @api
 */
final readonly class SessionCacheControlListener
{
    /** The request attribute that says the response embeds a CSRF token. */
    public const string CSRF_TOKEN_ATTRIBUTE = '_middag_csrf_token';

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -1000)]
    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $response = $event->getResponse();
        $optedOut = $response->headers->has(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER);
        $response->headers->remove(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER);

        if ($optedOut) {
            return;
        }

        $request = $event->getRequest();

        if (!$this->sessionUsed($request) && !$request->attributes->has(self::CSRF_TOKEN_ATTRIBUTE)) {
            return;
        }

        $response->setExpires(new DateTimeImmutable());
        $response->setPrivate();
        $response->setMaxAge(0);
        $response->headers->removeCacheControlDirective('s-maxage');
        $response->headers->addCacheControlDirective('must-revalidate');
    }

    private function sessionUsed(Request $request): bool
    {
        if (!$request->hasSession(true)) {
            return false;
        }

        $session = $request->getSession();

        return $session instanceof Session ? $session->getUsageIndex() > 0 : $session->isStarted();
    }
}
