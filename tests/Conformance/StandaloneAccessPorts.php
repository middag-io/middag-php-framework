<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Auth\SessionCapabilityChecker;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Session\ArraySession;
use Symfony\Component\HttpFoundation\Request;

/**
 * The standalone runtime's own ports, for the conformance kit: the session
 * authenticator over an in-memory session and the session capability checker.
 */
trait StandaloneAccessPorts
{
    private ?SessionAuthenticator $standaloneAuthenticator = null;

    protected function createGate(
        ?AuthenticatorInterface $authenticator = null,
        ?CapabilityCheckerInterface $capabilities = null,
    ): AccessGate {
        return new AccessGate(
            $authenticator,
            $capabilities,
            AccessDefault::forAuthenticator($authenticator instanceof AuthenticatorInterface),
        );
    }

    protected function authenticator(): AuthenticatorInterface
    {
        return $this->standaloneAuthenticator ??= new SessionAuthenticator(new ArraySession());
    }

    protected function capabilityChecker(): CapabilityCheckerInterface
    {
        return new SessionCapabilityChecker($this->authenticator());
    }

    protected function actAsAnonymous(): void
    {
        $this->authenticator()->logout();
    }

    protected function actAsUser(int|string $id, array $grantedKeys = []): void
    {
        $this->authenticator()->login($id, ['capabilities' => $grantedKeys]);
    }

    protected function requirement(string $key): CapabilityRequirement
    {
        return CapabilityRequirement::from($key);
    }

    protected function request(string $method): Request
    {
        return Request::create('/resource', $method);
    }
}
