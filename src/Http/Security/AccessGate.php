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
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * The one function that decides access (FW-020, The decision function).
 *
 * The checks run in a fixed order, and the first that fails ends the decision:
 *
 * 1. Login, when the action requires it, or when it declares nothing and the
 *    default is {@see AccessDefault::RequireLogin}. A missing authenticator,
 *    or one that throws, never grants.
 * 2. Capability: every requirement must be granted (AND). A missing checker,
 *    or one that throws, denies.
 * 3. CSRF (FW-021), when an authenticator or a session is bound
 *    ({@see self::csrfApplies()}) and the route did not opt out with
 *    `#[Csrf(disabled: true)]`: the verifier checks the token of the route's
 *    id. A safe request passes. A missing verifier refuses an unsafe request,
 *    and a verifier that throws refuses.
 *
 * A route that is public by opt-out is checked for neither login nor
 * capability; CSRF still applies to it.
 *
 * The default must agree with the authenticator, so a gate assembled by hand
 * cannot leave the routes that declare nothing open while a login exists, nor
 * demand a login that nothing can check: the constructor refuses any other pair
 * with a `LogicException`.
 *
 * Every target calls this function: the kernel listener, the conformance kit,
 * and a host entry that runs outside the HTTP kernel. No other code calls the
 * authenticator or the capability checker to decide access.
 *
 * @api
 */
final readonly class AccessGate
{
    public function __construct(
        private ?AuthenticatorInterface $authenticator,
        private ?CapabilityCheckerInterface $capabilities,
        private AccessDefault $default,
        private ?LoggerInterface $logger = null,
        private ?CsrfTokenVerifierInterface $csrf = null,
        private bool $sessionBound = false,
    ) {
        $bound = $authenticator instanceof AuthenticatorInterface;

        if ($bound && AccessDefault::Public === $default) {
            throw new LogicException(sprintf('The access default is Public but an %s is bound, so every route without #[Auth] would stay open; use AccessDefault::RequireLogin.', AuthenticatorInterface::class));
        }

        if (!$bound && AccessDefault::RequireLogin === $default) {
            throw new LogicException(sprintf('The access default is RequireLogin but no %s is bound, so it cannot be enforced; bind an authenticator or use AccessDefault::Public.', AuthenticatorInterface::class));
        }
    }

    public function decide(AccessRequirements $requirements, Request $request): AccessOutcome
    {
        if (AccessSource::OptOut === $requirements->source) {
            return $this->csrfAccepted($requirements, $request) ? AccessOutcome::Granted : AccessOutcome::CsrfRejected;
        }

        $loginNeeded = $requirements->login
            || (AccessSource::Undeclared === $requirements->source && AccessDefault::RequireLogin === $this->default);

        if ($loginNeeded && !$this->authenticated($request)) {
            return AccessOutcome::LoginRequired;
        }

        foreach ($requirements->requirements as $requirement) {
            if (!$this->granted($requirement, $request)) {
                return AccessOutcome::CapabilityDenied;
            }
        }

        return $this->csrfAccepted($requirements, $request) ? AccessOutcome::Granted : AccessOutcome::CsrfRejected;
    }

    /**
     * The one condition under which the CSRF step exists: an authenticator or a
     * session is bound. The gate, the boot check, the registration of the token
     * share listener and the route access report all call it, and none restates
     * it.
     */
    public static function csrfApplies(bool $authenticatorBound, bool $sessionBound): bool
    {
        return $authenticatorBound || $sessionBound;
    }

    /**
     * Whether the CSRF step applies to this gate: {@see self::csrfApplies()}
     * over the ports it holds.
     */
    public function appliesCsrf(): bool
    {
        return self::csrfApplies($this->authenticator instanceof AuthenticatorInterface, $this->sessionBound);
    }

    /**
     * Whether an authenticator is bound. The listener uses it to tell a
     * missing port (401 for every client) from a caller who is not logged in.
     */
    public function hasAuthenticator(): bool
    {
        return $this->authenticator instanceof AuthenticatorInterface;
    }

    /**
     * Step 3. A missing verifier never opens the gate: an unsafe request is
     * refused, and the refusal is logged at critical. A verifier that throws
     * refuses too.
     */
    private function csrfAccepted(AccessRequirements $requirements, Request $request): bool
    {
        if ($requirements->csrfExempt || !$this->appliesCsrf()) {
            return true;
        }

        if (!$this->csrf instanceof CsrfTokenVerifierInterface) {
            if (SafeRequest::check($request)) {
                return true;
            }

            $this->logger?->critical('The route {path} needs a CSRF check and no CSRF verifier is bound; the request is refused.', [
                'path' => $request->getPathInfo(),
            ]);

            return false;
        }

        try {
            return $this->csrf->isRequestValid($request, $requirements->csrfTokenId);
        } catch (Throwable $throwable) {
            $this->logger?->error('The CSRF verifier failed for {path}; the request is refused.', [
                'path' => $request->getPathInfo(),
                'exception' => $throwable,
            ]);

            return false;
        }
    }

    private function authenticated(Request $request): bool
    {
        if (!$this->authenticator instanceof AuthenticatorInterface) {
            $this->logger?->critical('The route {path} requires login and no authenticator is bound; the request is refused.', [
                'path' => $request->getPathInfo(),
            ]);

            return false;
        }

        try {
            return $this->authenticator->check();
        } catch (Throwable $throwable) {
            $this->logger?->error('The authenticator failed while checking {path}; the request is refused.', [
                'path' => $request->getPathInfo(),
                'exception' => $throwable,
            ]);

            return false;
        }
    }

    private function granted(CapabilityRequirement $requirement, Request $request): bool
    {
        if (!$this->capabilities instanceof CapabilityCheckerInterface) {
            $this->logger?->critical('The route {path} requires a capability and no capability checker is bound; the request is refused.', [
                'path' => $request->getPathInfo(),
            ]);

            return false;
        }

        try {
            return $this->capabilities->isGranted($requirement);
        } catch (Throwable $throwable) {
            $this->logger?->error('The capability checker failed for {capability} on {path}; the request is refused.', [
                'capability' => $requirement->key() ?? $requirement->definitionClass ?? 'definition',
                'path' => $request->getPathInfo(),
                'exception' => $throwable,
            ]);

            return false;
        }
    }
}
