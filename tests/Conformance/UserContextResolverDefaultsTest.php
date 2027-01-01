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

use Middag\Framework\Bus\Conformance\UserContextResolverConformanceTestCase;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Runtime\Internal\StandaloneUserContextResolver;
use Middag\Framework\Tests\Http\Support\StandaloneSession;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * The user context kit run against what the standalone composition binds for
 * an authenticated application, {@see StandaloneUserContextResolver} over the
 * session authenticator with the request stack, on an in-memory session. A
 * user acts inside a request; system work is the same process with no request
 * on the stack (a CLI command, a worker), the user still in the session.
 *
 * @internal
 */
final class UserContextResolverDefaultsTest extends UserContextResolverConformanceTestCase
{
    private ?Session $session = null;

    private ?SessionAuthenticator $authenticator = null;

    private RequestStack $requests;

    protected function setUp(): void
    {
        $this->requests = new RequestStack();
    }

    protected function createResolver(): UserContextResolverInterface
    {
        return new StandaloneUserContextResolver($this->requests, $this->authenticator(...));
    }

    protected function actAsAnonymous(): void
    {
        $this->inRequest();
        $this->authenticator()->logout();
    }

    protected function actAsUser(int|string $id): void
    {
        $this->inRequest();
        $this->authenticator()->login($id);
    }

    protected function actAsSystemWork(): void
    {
        while ($this->requests->pop() instanceof Request) {
            // A CLI command or a worker: no request, the session keeps its user.
        }
    }

    protected function supportsImpersonation(): bool
    {
        return false;
    }

    private function inRequest(): void
    {
        if (!$this->requests->getMainRequest() instanceof Request) {
            $this->requests->push(Request::create('/'));
        }
    }

    private function authenticator(): SessionAuthenticator
    {
        $this->session ??= StandaloneSession::session();

        return $this->authenticator ??= new SessionAuthenticator($this->session, StandaloneSession::storage($this->session), '/login', $this->requests);
    }
}
