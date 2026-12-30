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

use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The server side of the Inertia protocol that depends on the dispatched
 * request, on `kernel.response`, in two steps.
 *
 * {@see self::upgradeRedirect()} (priority 20):
 *
 * - on an Inertia request, a redirect to another site (another scheme, host or
 *   port) is a 409 with `X-Inertia-Location`, so the client does a full page
 *   visit there, with a GET, whatever the status of the redirect was;
 * - on an Inertia request, a 301 or 302 answer to a PUT, PATCH or DELETE is
 *   promoted to 303, so the client follows with a GET; a redirect after a POST
 *   keeps its status;
 * - on an Inertia GET whose `X-Inertia-Version` no longer matches the server's
 *   version (`{contract}.{build}`), the answer is a 409 with `X-Inertia-Location`, so the client
 *   does a full page visit.
 *
 * {@see self::addVary()} (priority -20, after `#[Cache]` on both Symfony lines):
 * every response varies on `X-Inertia`, so a shared cache never serves a JSON
 * page object to a document navigation (or the reverse) for one URL. It runs
 * after the cache listener, whose `vary` option skips itself when the response
 * already varies, so `#[Cache(vary: [...])]` keeps its own entries.
 *
 * Both read the request from the event, never from the PHP globals.
 *
 * @api
 */
final class InertiaResponseListener
{
    #[AsEventListener(event: KernelEvents::RESPONSE, method: 'upgradeRedirect', priority: 20)]
    public function upgradeRedirect(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();

        if (!$request->headers->has('X-Inertia')) {
            return;
        }

        $elsewhere = $this->addressOfAnotherSite($request, $response);

        if ($elsewhere !== null) {
            $event->setResponse($this->fullVisit($elsewhere, $response));

            return;
        }

        // A response that already names its own location (a hard redirect to
        // login) keeps it: the client does the full visit either way.
        if (!$response->headers->has('X-Inertia-Location') && $this->versionMismatch($request)) {
            $event->setResponse($this->locationResponse($request, $response));

            return;
        }

        if (
            in_array($request->getMethod(), ['PUT', 'PATCH', 'DELETE'], true)
            && in_array($response->getStatusCode(), [Response::HTTP_MOVED_PERMANENTLY, Response::HTTP_FOUND], true)
        ) {
            $response->setStatusCode(Response::HTTP_SEE_OTHER);
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, method: 'addVary', priority: -20)]
    public function addVary(ResponseEvent $event): void
    {
        $this->varyOnInertia($event->getResponse());
    }

    private function versionMismatch(Request $request): bool
    {
        return $request->isMethod('GET')
            && $request->headers->has('X-Inertia-Version')
            && $request->headers->get('X-Inertia-Version') !== InertiaVersionManager::getVersion();
    }

    private function locationResponse(Request $request, Response $original): Response
    {
        // The URL the browser is on, the same source as the page's `url`, so a
        // request a host routed (an admin page, a plugin entry script) reloads
        // the host's URL, not the route's path.
        $response = new Response('', Response::HTTP_CONFLICT, ['X-Inertia-Location' => $request->getSchemeAndHttpHost() . $request->getRequestUri()]);

        $this->keepCookies($original, $response);
        $this->varyOnInertia($response);

        return $response;
    }

    /**
     * The redirect, with everything that it carried but the body.
     */
    private function fullVisit(string $address, Response $redirect): Response
    {
        $response = new Response('', Response::HTTP_CONFLICT, $redirect->headers->allPreserveCaseWithoutCookies());

        foreach (['Location', 'Content-Type', 'Content-Length'] as $name) {
            $response->headers->remove($name);
        }

        $response->headers->set('X-Inertia-Location', $address);
        $this->keepCookies($redirect, $response);
        $this->varyOnInertia($response);

        return $response;
    }

    /**
     * Where a redirect goes, when it is a page of another origin; null for one
     * of this site and for what is not a redirect. The address is read as a
     * browser reads it. One that is written in an unusual way counts as of
     * another site: the full visit gets there too.
     */
    private function addressOfAnotherSite(Request $request, Response $response): ?string
    {
        // A 201 names what was made, and nobody follows it.
        if (!$response->isRedirect() || $response->getStatusCode() === Response::HTTP_CREATED) {
            return null;
        }

        // A browser takes these away, and reads a backslash as a slash.
        $address = str_replace(["\t", "\r", "\n"], '', trim((string) $response->headers->get('Location'), "\x00..\x20"));

        // A relative address stays here. One of another scheme, such as `mailto:`, is not a page: it stays a redirect.
        if (preg_match('~^(?:(https?):|(?=//))/*([^/?#]*)~i', strtr($address, '\\', '/'), $match) !== 1) {
            return null;
        }

        $scheme = $match[1] === '' ? $request->getScheme() : strtolower($match[1]);
        $host = (string) preg_replace($scheme === 'https' ? '/:443$/D' : '/:80$/D', '', strtolower($match[2]));

        return $scheme . '://' . $host === strtolower($request->getSchemeAndHttpHost()) ? null : $address;
    }

    /**
     * Keep what the rest of the pipeline attached to the original answer: a
     * session cookie must not be lost to the full page visit.
     */
    private function keepCookies(Response $original, Response $response): void
    {
        foreach ($original->headers->getCookies() as $cookie) {
            $response->headers->setCookie($cookie);
        }
    }

    private function varyOnInertia(Response $response): void
    {
        $vary = $response->getVary();

        if (!in_array('X-Inertia', $vary, true)) {
            $vary[] = 'X-Inertia';
            $response->setVary($vary);
        }
    }
}
