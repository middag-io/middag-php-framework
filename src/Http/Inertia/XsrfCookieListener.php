<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Inertia;

use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Writes the `XSRF-TOKEN` cookie the Inertia client echoes back as the
 * `X-XSRF-TOKEN` header (FW-021).
 *
 * This is the documented exception of the Inertia layer: the name, the cookie
 * readable by script (not `HttpOnly`) and the header come from the axios
 * convention. The value is the same masked token as the `csrfToken` prop, so it
 * changes on every response and is never the stored token.
 *
 * It runs on `kernel.response` at priority -100, on the main request, and only
 * when the request carries {@see CsrfTokenShareListener::REQUEST_ATTRIBUTE}.
 * `Path`, `Domain`, `Secure` and `SameSite` are the options of the session
 * cookie, `/`, none, the request and `lax` by default: a `secure` of null
 * follows `isSecure()` (trusted proxies apply), `true` forces `Secure` and
 * `false` never sets it. The composition passes its own values through the
 * `middag.session.cookie_path`, `middag.session.cookie_domain`,
 * `middag.session.cookie_secure` and `middag.session.cookie_samesite` parameters.
 *
 * The name is {@see self::COOKIE} unless the composition passes another one
 * (`middag.session.xsrf_cookie_name`): two applications on one origin and one
 * cookie path would otherwise overwrite each other's cookie. A client then
 * reads the cookie by that name; the header it echoes stays `X-XSRF-TOKEN`.
 *
 * @api
 */
final readonly class XsrfCookieListener
{
    public const string COOKIE = 'XSRF-TOKEN';

    /**
     * @internal only the kernel builds it
     *
     * @param null|''|'lax'|'none'|'strict' $sameSite the values Cookie accepts; it rejects any other
     */
    public function __construct(
        private string $path = '/',
        private ?string $sameSite = Cookie::SAMESITE_LAX,
        private ?string $domain = null,
        private ?bool $secure = null,
        private string $name = self::COOKIE,
    ) {}

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -100)]
    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $token = $request->attributes->get(CsrfTokenShareListener::REQUEST_ATTRIBUTE);

        if (!is_string($token) || '' === $token) {
            return;
        }

        $event->getResponse()->headers->setCookie(
            Cookie::create($this->name, $token, 0, $this->path, $this->domain, $this->secure ?? $request->isSecure(), false, false, $this->sameSite),
        );
    }
}
