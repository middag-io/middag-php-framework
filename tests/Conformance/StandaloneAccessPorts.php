<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Auth\SessionCapabilityChecker;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\SessionGenerationStoreInterface;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\CsrfTokenVerifierFactory;
use Middag\Framework\Http\Security\SymfonyCsrfTokenVerifier;
use Middag\Framework\Tests\Http\Support\ArrayCapabilitySource;
use Middag\Framework\Tests\Http\Support\StandaloneSession;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * The standalone runtime's own ports, for the conformance kit: the session
 * authenticator over an in-memory session, the session capability checker and the Symfony
 * CSRF verifier over the same session. Each session a clause opens is a Symfony
 * session of its own, and all of them read one store of generations.
 */
trait StandaloneAccessPorts
{
    private ?SessionAuthenticator $standaloneAuthenticator = null;

    private ?Session $standaloneSession = null;

    private ?SessionGenerationStoreInterface $standaloneGenerations = null;

    private ?ArrayCapabilitySource $standaloneCapabilities = null;

    /** @var array<string, Session> */
    private array $openedSessions = [];

    protected function createGate(
        ?AuthenticatorInterface $authenticator = null,
        ?CapabilityCheckerInterface $capabilities = null,
    ): AccessGate {
        return new AccessGate(
            $authenticator,
            $capabilities,
            AccessDefault::forAuthenticator($authenticator instanceof AuthenticatorInterface),
            null,
            new SymfonyCsrfTokenVerifier(new CsrfTokenVerifierFactory(StandaloneSession::storage($this->standaloneSession()))),
        );
    }

    protected function authenticator(): AuthenticatorInterface
    {
        return $this->standaloneAuthenticator ??= StandaloneSession::authenticator($this->standaloneSession(), generations: $this->generations());
    }

    protected function capabilityChecker(): CapabilityCheckerInterface
    {
        return new SessionCapabilityChecker($this->authenticator(), $this->capabilities());
    }

    protected function actAsAnonymous(): void
    {
        $this->authenticator()->logout();
    }

    protected function actAsUser(int|string $id, array $grantedKeys = []): void
    {
        $this->capabilities()->capabilities[$id] = $grantedKeys;
        $this->authenticator()->login($id);
    }

    protected function requirement(string $key): CapabilityRequirement
    {
        return CapabilityRequirement::from($key);
    }

    protected function request(string $method): Request
    {
        return Request::create('/resource', $method);
    }

    protected function openSession(int|string $id): string
    {
        $key = 'session-' . count($this->openedSessions);
        $this->openedSessions[$key] = StandaloneSession::session();
        $this->actWithSession($key);
        $this->actAsUser($id);

        return $key;
    }

    protected function actWithSession(string $session): void
    {
        $this->standaloneSession = $this->openedSessions[$session];
        $this->standaloneAuthenticator = null;
    }

    protected function generations(): ?SessionGenerationStoreInterface
    {
        return $this->standaloneGenerations ??= StandaloneSession::generations();
    }

    private function capabilities(): ArrayCapabilitySource
    {
        return $this->standaloneCapabilities ??= new ArrayCapabilitySource();
    }

    private function standaloneSession(): Session
    {
        return $this->standaloneSession ??= StandaloneSession::session();
    }
}
