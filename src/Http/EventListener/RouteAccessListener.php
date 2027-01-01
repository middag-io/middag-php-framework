<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\EventListener;

use LogicException;
use Middag\Framework\Exception\MiddagAuthenticationException;
use Middag\Framework\Exception\MiddagAuthorizationException;
use Middag\Framework\Exception\MiddagCsrfTokenMismatchException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Request\ExpectsJson;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\Contract\HostLoginPolicyInterface;
use Middag\Framework\Http\Security\TargetPath;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The access gate on `kernel.controller` (priority 128): before the route
 * middleware (64), the controller lifecycle (40) and the resolution of the
 * action's arguments. It reads the requirements of whatever handler the route
 * resolved ({@see AccessRequirementReader::forCallable()}: a controller action,
 * an invokable, a closure) and asks {@see AccessGate::decide()}. It decides
 * nothing itself; it only turns the outcome into an answer.
 *
 * | Outcome | Answer |
 * |---|---|
 * | `LoginRequired`, Inertia visit | 409 with `X-Inertia-Location` set to the login URL |
 * | `LoginRequired`, client that expects JSON | {@see MiddagAuthenticationException} (401 with `WWW-Authenticate`) |
 * | `LoginRequired`, browser | 303 to the login URL, the requested page saved in {@see TargetPath} |
 * | `LoginRequired`, no authenticator bound | 401 for every client, never a redirect |
 * | `CapabilityDenied` | {@see MiddagAuthorizationException} (403) |
 * | `CsrfRejected` | {@see MiddagCsrfTokenMismatchException} (403, code `csrf_token_mismatch`) |
 *
 * Every refusal, a redirect or a 401/403 exception, answers through
 * {@see RefuseController}, so the arguments of the refused action are never
 * resolved and the exception is raised when the replacement controller runs,
 * not from this listener. A path-style login path (`/login`) is
 * relative to the application entry point and gets the request's base URL; a
 * value with a scheme and host is used as given. The gate applies to
 * sub-requests too.
 *
 * A bound {@see HostLoginPolicyInterface} is read on every request: when the
 * gate grants and the policy says the host requires a login, the answer is the
 * `LoginRequired` one; and the policy, not {@see TargetPath}, remembers the page
 * to go back to. The policy is called only when {@see TargetPath::save()} would
 * save, with the same validated local target ({@see TargetPath::targetOf()}).
 * Without a policy nothing changes.
 *
 * Extension point for a host adapter: the gate has no overridable step. A
 * platform check (a CSRF opt-out, a sesskey, a nonce) is a `kernel.controller`
 * listener registered below priority 64, which runs after the gate has
 * accepted.
 *
 * @api
 */
final readonly class RouteAccessListener
{
    /**
     * @internal only the kernel builds it
     */
    public function __construct(
        private AccessGate $gate,
        private AccessRequirementReader $reader,
        private ?AuthenticatorInterface $authenticator,
        private string $challenge = 'Session',
        private ?LoggerInterface $logger = null,
        private ?HostLoginPolicyInterface $loginPolicy = null,
    ) {}

    #[AsEventListener(event: KernelEvents::CONTROLLER, priority: 128)]
    public function __invoke(ControllerEvent $event): void
    {
        try {
            $requirements = $this->reader->forCallable($event->getController());
        } catch (LogicException $logicException) {
            $this->logger?->error('The access of a route cannot be read; the request is refused.', ['exception' => $logicException]);
            RefuseController::fail($event, $logicException);

            return;
        }

        $request = $event->getRequest();

        switch ($this->gate->decide($requirements, $request)) {
            case AccessOutcome::Granted:
                if ($this->loginPolicy instanceof HostLoginPolicyInterface && $this->loginPolicy->loginRequired($request)) {
                    $this->refuseLogin($event, $request);
                }

                return;

            case AccessOutcome::CapabilityDenied:
                RefuseController::fail($event, new MiddagAuthorizationException('Access denied.'));

                return;

            case AccessOutcome::CsrfRejected:
                RefuseController::fail($event, new MiddagCsrfTokenMismatchException('CSRF token mismatch.'));

                return;

            case AccessOutcome::LoginRequired:
                $this->refuseLogin($event, $request);
        }
    }

    private function refuseLogin(ControllerEvent $event, Request $request): void
    {
        if (!$this->authenticator instanceof AuthenticatorInterface) {
            RefuseController::fail($event, new MiddagAuthenticationException('Authentication required.', $this->challenge));

            return;
        }

        $inertia = $request->headers->has('X-Inertia');

        if (!$inertia && ExpectsJson::check($request)) {
            RefuseController::fail($event, new MiddagAuthenticationException('Authentication required.', $this->challenge));

            return;
        }

        if ($this->loginPolicy instanceof HostLoginPolicyInterface) {
            $target = TargetPath::targetOf($request);

            if (null !== $target) {
                $this->loginPolicy->rememberTarget($request, $target);
            }
        } elseif ($request->hasSession()) {
            TargetPath::save($request->getSession(), $request);
        }

        $url = $this->loginUrl($request, $this->authenticator);

        RefuseController::apply($event, $inertia
            ? new Response('', Response::HTTP_CONFLICT, ['X-Inertia-Location' => $url])
            : new RedirectResponse($url, Response::HTTP_SEE_OTHER));
    }

    /**
     * A login path that starts with a single `/` is relative to the application
     * entry point, so the request's base URL is prefixed; any other value (a
     * full URL with scheme and host) is used as given.
     */
    private function loginUrl(Request $request, AuthenticatorInterface $authenticator): string
    {
        $path = $authenticator->loginPath();

        return str_starts_with($path, '/') && !str_starts_with($path, '//') ? $request->getBaseUrl() . $path : $path;
    }
}
