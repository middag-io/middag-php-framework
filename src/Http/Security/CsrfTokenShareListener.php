<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security;

use LogicException;
use Middag\Framework\Http\Inertia\InertiaManager;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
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
 * An anonymous GET of a public route therefore opens a session. A route that
 * opted out never touches the session through CSRF.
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

    public function __construct(
        private CsrfTokenVerifierInterface $verifier,
        private AccessRequirementReader $reader,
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
            return;
        }

        if ($requirements->csrfExempt) {
            return;
        }

        $request = $event->getRequest();
        $token = $this->verifier->getToken($request, $requirements->csrfTokenId);

        InertiaManager::share(self::PROP, $token);
        $request->attributes->set(self::REQUEST_ATTRIBUTE, $token);
    }
}
