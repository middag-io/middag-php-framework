<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security;

use LogicException;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Session\FlashShareListener;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Shares the CSRF token after the access gate accepted the request (FW-021).
 *
 * It runs on `kernel.controller` at priority 118, just below the gate (128), on
 * the main request only. For every route that did not opt out with
 * `#[Csrf(disabled: true)]`, safe or not, public or not, it asks the verifier
 * for the token of the route's id once, shares it as the Inertia prop
 * `csrfToken` and puts it in the request attribute
 * {@see self::REQUEST_ATTRIBUTE}, which the `XSRF-TOKEN` cookie listener reads.
 * A visitor with no session on a public page of an application with no host gets
 * no token: the origin of the request protects its form
 * ({@see AccessGate::checksTheOriginAlone()}), so the page opens no session; if
 * the action opened one, the page is written with a token. A
 * route that opted out never touches the session through CSRF, and neither does one whose
 * controller cannot be read: all three share `csrfToken` as `null`, so the prop is
 * always present on a main request, like `flash` and `errors`
 * ({@see FlashShareListener}). A sub-request is
 * left alone, as that listener leaves it.
 *
 * A login or logout rotates the session (new id) and clears the tokens inside
 * the action, after the token was shared. {@see self::refresh()} runs on
 * `kernel.response` (priority -90, before the cookie listener at -100) and, only
 * when the session id changed during the request, asks the verifier again so the
 * attribute, and with it the cookie, carries a token that validates in the
 * migrated session. Without a rotation the attribute is left untouched. When
 * the action opened the first session of the visitor, such as a login, the
 * attribute carries its first token.
 *
 * It decides nothing: a request that reaches it was already accepted. The
 * composition registers it only when {@see AccessGate::csrfApplies()} is true.
 *
 * @api
 */
final readonly class CsrfTokenShareListener
{
    /** The request attribute that carries the shared token. */
    public const string REQUEST_ATTRIBUTE = '_middag_csrf_token';

    /** The name of the Inertia prop. */
    public const string PROP = 'csrfToken';

    /** The request attributes remembered for {@see self::refresh()}. */
    private const string TOKEN_ID_ATTRIBUTE = '_middag_csrf_token_id';

    private const string SESSION_ID_ATTRIBUTE = '_middag_csrf_session_id';

    /**
     * @internal only the kernel builds it
     */
    public function __construct(
        private CsrfTokenVerifierInterface $verifier,
        private AccessRequirementReader $reader,
        private ?AccessGate $gate = null,
    ) {}

    #[AsEventListener(event: KernelEvents::CONTROLLER, priority: 118)]
    public function __invoke(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        try {
            $requirements = $this->reader->forCallable($event->getController());
        } catch (LogicException) {
            InertiaManager::share(self::PROP, null);

            return;
        }

        if ($requirements->csrfExempt) {
            InertiaManager::share(self::PROP, null);

            return;
        }

        $request = $event->getRequest();

        if ($this->gate?->checksTheOriginAlone($requirements, $request) === true && !$request->getSession()->isStarted()) {
            // Asked when the page is written: the action may have opened the session.
            InertiaManager::share(self::PROP, fn (): ?string => $this->tokenOfAnOpenSession($request, $requirements->csrfTokenId));
            $request->attributes->set(self::TOKEN_ID_ATTRIBUTE, $requirements->csrfTokenId);
            $request->attributes->set(self::SESSION_ID_ATTRIBUTE, '');

            return;
        }

        $token = $this->verifier->getToken($request, $requirements->csrfTokenId);

        InertiaManager::share(self::PROP, $token);
        $request->attributes->set(self::REQUEST_ATTRIBUTE, $token);

        if ($request->hasSession()) {
            $request->attributes->set(self::TOKEN_ID_ATTRIBUTE, $requirements->csrfTokenId);
            $request->attributes->set(self::SESSION_ID_ATTRIBUTE, $request->getSession()->getId());
        }
    }

    /**
     * Re-reads the token when the action migrated the session (login, logout),
     * so the response cookie does not carry a token the rotation invalidated.
     */
    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -90)]
    public function refresh(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $sessionId = $request->attributes->get(self::SESSION_ID_ATTRIBUTE);
        $tokenId = $request->attributes->get(self::TOKEN_ID_ATTRIBUTE);

        if (!$event->isMainRequest() || !is_string($sessionId) || !is_string($tokenId) || !$request->hasSession()) {
            return;
        }

        // Asking a session that never started for its id is not a reason to start one.
        if (!$request->getSession()->isStarted() || $request->getSession()->getId() === $sessionId) {
            return;
        }

        $request->attributes->set(self::REQUEST_ATTRIBUTE, $this->verifier->getToken($request, $tokenId));
        $request->attributes->set(self::SESSION_ID_ATTRIBUTE, $request->getSession()->getId());
    }

    private function tokenOfAnOpenSession(Request $request, string $tokenId): ?string
    {
        return $request->getSession()->isStarted() ? $this->verifier->getToken($request, $tokenId) : null;
    }
}
