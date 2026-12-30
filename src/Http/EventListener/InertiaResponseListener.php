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
use Middag\Framework\Http\Session\FlashedErrors;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use WeakMap;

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
 * A 409 with `X-Inertia-Location` also says {@see self::ACCEPTED} when the action
 * itself answered a visit that writes: what the person sent was taken, and the
 * browser may leave the page without asking. A refusal (access, CSRF, route
 * middleware), an exception, a new version and an answer that keeps validation
 * errors for the next page never say it, nor does one that somebody changed after
 * the action. An action that refuses by itself, with a redirect, sets the header to `0`.
 *
 * @api
 */
final class InertiaResponseListener
{
    /** `1` in a full page visit that the action answered after it took what was sent. */
    public const string ACCEPTED = 'X-Middag-Accepted';

    /** Before and after every other listener, the ones of Symfony 8 at 10000 and -10100 included. */
    private const int FIRST = 20_000;

    private const int LAST = -20_000;

    /** @var WeakMap<Request, callable> the action that the route of a visit that writes has, before anybody changes it, the access gate included */
    private WeakMap $actions;

    /** @var WeakMap<Request, true> the ones whose action is what runs next */
    private WeakMap $running;

    /** @var WeakMap<Request, array{Response, ?string}> what the action answered, and where it goes */
    private WeakMap $answers;

    /** @var WeakMap<Request, ?string> where the answers that say {@see self::ACCEPTED} by this listener go */
    private WeakMap $accepted;

    public function __construct(private readonly string $errorsKey = FlashedErrors::DEFAULT_KEY)
    {
        $this->actions = new WeakMap();
        $this->running = new WeakMap();
        $this->answers = new WeakMap();
        $this->accepted = new WeakMap();
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER, method: 'keepAction', priority: self::FIRST)]
    public function keepAction(ControllerEvent $event): void
    {
        $request = $event->getRequest();

        if ($event->isMainRequest() && $request->headers->has('X-Inertia') && in_array($request->getMethod(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $this->actions[$request] = $event->getController();
        }
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, method: 'actionRuns', priority: self::LAST)]
    public function actionRuns(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();

        if (($this->actions[$request] ?? null) === $event->getController()) {
            $this->running[$request] = true;
        }

        unset($this->actions[$request]);
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, method: 'actionFailed', priority: self::FIRST)]
    public function actionFailed(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        unset($this->actions[$request], $this->running[$request], $this->answers[$request]);
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, method: 'keepAnswer', priority: self::FIRST)]
    public function keepAnswer(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest()) {
            // The action asked another one, whose answer may be a refusal that it hands on.
            $this->running = new WeakMap();

            return;
        }

        if (isset($this->running[$request])) {
            $this->answers[$request] = [$event->getResponse(), self::addressOf($event->getResponse())];
            unset($this->running[$request]);
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, method: 'upgradeRedirect', priority: 20)]
    public function upgradeRedirect(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();

        if (!$request->headers->has('X-Inertia')) {
            return;
        }

        $accepted = $this->isAccepted($request, $response);
        $elsewhere = $this->addressOfAnotherSite($request, $response);

        if ($elsewhere !== null) {
            $response = $this->fullVisit($elsewhere, $response);
            $event->setResponse($response);
        }

        if ($response->headers->has('X-Inertia-Location')) {
            if ($accepted && !$response->headers->has(self::ACCEPTED)) {
                $response->headers->set(self::ACCEPTED, '1');
                $this->accepted[$request] = self::addressOf($response);
            }

            return;
        }

        if ($this->versionMismatch($request)) {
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

    /** Somebody sent the person to another place after all: that is not what the action answered. */
    #[AsEventListener(event: KernelEvents::RESPONSE, method: 'keepAccepted', priority: self::LAST)]
    public function keepAccepted(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        if (isset($this->accepted[$request]) && $this->accepted[$request] !== self::addressOf($event->getResponse())) {
            $event->getResponse()->headers->remove(self::ACCEPTED);
        }

        unset($this->accepted[$request]);
    }

    /**
     * Whether the action took what a visit sent, and this is still its answer.
     */
    private function isAccepted(Request $request, Response $response): bool
    {
        $answer = $this->answers[$request] ?? null;
        unset($this->answers[$request]);

        return $answer === [$response, self::addressOf($response)] && !$this->keepsErrors($request);
    }

    /**
     * The errors that the next page shows. The ones of the page before were read when
     * this request began, so what is there now is of this one.
     */
    private function keepsErrors(Request $request): bool
    {
        $session = $request->hasSession() ? $request->getSession() : null;

        return $session instanceof SessionInterface && $session->isStarted() && $session->has($this->errorsKey);
    }

    private static function addressOf(Response $response): ?string
    {
        return $response->headers->get('X-Inertia-Location') ?? $response->headers->get('Location');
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
