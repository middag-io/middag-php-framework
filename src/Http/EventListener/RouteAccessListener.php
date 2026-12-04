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

use LogicException;
use Middag\Framework\Exception\MiddagAuthenticationException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityRequirementAwareInterface;
use Middag\Framework\Http\Contract\ControllerInterface;
use Middag\Framework\Http\Contract\PublicRouteAwareInterface;
use Middag\Framework\Http\Request\ExpectsJson;
use Middag\Framework\Http\Routing\ActionAttributeReader;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The access gate, on `kernel.controller` (priority 128): before the route
 * middleware (64), the controller lifecycle (40) and the resolution of the
 * action's arguments.
 *
 * It reads the `#[Auth]` of the action along its whole path
 * ({@see ActionAttributeReader::auth()}), forwards it to the controller as the
 * controller bases read it (`setRequireLogin()`, `setRequireCapabilities()`,
 * the rich requirements for a controller that opts in, and
 * `disableAuthentication()` for `#[Auth(login: false)]`), and decides:
 *
 * - an action that requires login, with no {@see AuthenticatorInterface} bound,
 *   is refused with a 401: the gate fails closed, it never lets the action
 *   run unchecked;
 * - with an authenticator whose `check()` is false: an Inertia visit gets a 409
 *   with `X-Inertia-Location`, a JSON client a 401
 *   ({@see MiddagAuthenticationException}), any other request a 303 to the
 *   login path;
 * - a handler that is not a controller instance but declares `#[Auth]` (a
 *   closure, an invokable, a static action) is refused with a `LogicException`,
 *   because the gate can apply `#[Auth]` only to a controller.
 *
 * A refusal answers through {@see RefuseController}, so the arguments of the
 * refused action are never resolved. An action with no `#[Auth]` anywhere is
 * open; the default of undeclared actions belongs to the access invariant.
 *
 * Extension point for a host adapter: the gate has no overridable step. A
 * platform check (a CSRF opt-out, a sesskey, a nonce) is a `kernel.controller`
 * listener registered below priority 64, which runs after the gate has
 * accepted and may read the platform attributes of the controller.
 *
 * @api
 */
final readonly class RouteAccessListener
{
    public function __construct(
        private ?AuthenticatorInterface $authenticator = null,
        private ActionAttributeReader $reader = new ActionAttributeReader(),
    ) {}

    #[AsEventListener(event: KernelEvents::CONTROLLER, priority: 128)]
    public function __invoke(ControllerEvent $event): void
    {
        try {
            $target = $this->reader->actionOf($event->getController());

            if (null === $target) {
                return;
            }

            [$handler, $method] = $target;

            if (!$handler instanceof ControllerInterface) {
                $this->reader->refuseUncheckedHandler($handler, $method);

                return;
            }
        } catch (LogicException $logicException) {
            RefuseController::fail($event, $logicException);

            return;
        }

        $auth = $this->reader->auth($handler, $method);

        $this->forward($handler, $auth);

        if (!$auth instanceof Auth || !$auth->login) {
            return;
        }

        $request = $event->getRequest();

        if (!$this->authenticator instanceof AuthenticatorInterface) {
            throw new MiddagAuthenticationException('Authentication required.');
        }

        if ($this->authenticator->check()) {
            return;
        }

        RefuseController::apply($event, $this->refusal($request, $this->authenticator));
    }

    /**
     * The answer to an unauthenticated visit: an Inertia visit gets the 409 the
     * client turns into a full visit to the login page, a browser a 303 to the
     * login path. A JSON client gets the 401, thrown.
     *
     * @throws MiddagAuthenticationException
     */
    private function refusal(Request $request, AuthenticatorInterface $authenticator): Response
    {
        if ($request->headers->get('X-Inertia')) {
            return new Response('', Response::HTTP_CONFLICT, ['X-Inertia-Location' => $authenticator->loginPath()]);
        }

        if (ExpectsJson::check($request)) {
            throw new MiddagAuthenticationException('Authentication required.');
        }

        return new RedirectResponse($authenticator->loginPath(), Response::HTTP_SEE_OTHER);
    }

    /**
     * Forwards the declared `#[Auth]` to the controller: the login flag, the
     * string capability surface and, for a controller that opts in, the rich
     * requirement list; a public route is signalled to a controller that runs
     * an authentication pass of its own.
     */
    private function forward(ControllerInterface $controller, ?Auth $auth): void
    {
        if (!$auth instanceof Auth) {
            return;
        }

        if (!$auth->login) {
            if ($controller instanceof PublicRouteAwareInterface) {
                $controller->disableAuthentication();
            }

            return;
        }

        $controller->setRequireLogin();

        // String surface: the union of capabilities with the nearest declared
        // context and instance id. Exact only when every declaration on the path
        // shares one scope; the requirements below keep each capability's own.
        if ([] !== $auth->capabilities) {
            $controller->setRequireCapabilities($auth->capabilities, $auth->context, $auth->instanceId);
        }

        if ([] !== $auth->requirements && $controller instanceof CapabilityRequirementAwareInterface) {
            $controller->setRequireCapabilityRequirements($auth->requirements);
        }
    }
}
