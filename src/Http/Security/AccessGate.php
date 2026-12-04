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
 *
 * A route that is public by opt-out is checked for neither. The CSRF step joins
 * this function with the session and CSRF listeners (FW-021); until then CSRF is
 * enforced where it was, by the standalone CSRF middleware.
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
            return AccessOutcome::Granted;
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

        return AccessOutcome::Granted;
    }

    /**
     * Whether an authenticator is bound. The listener uses it to tell a
     * missing port (401 for every client) from a caller who is not logged in.
     */
    public function hasAuthenticator(): bool
    {
        return $this->authenticator instanceof AuthenticatorInterface;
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
