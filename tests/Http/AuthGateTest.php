<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\Session\ArraySession;
use Middag\Framework\Tests\Http\Fixture\GatedController;
use Middag\Framework\Tests\Http\Fixture\InheritingGuardController;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The OSS #[Auth] gate. A login-required action denies unauthenticated
 * access (per request type); with no AuthenticatorInterface bound it fails
 * closed with a 401 and the action never runs. An action with no #[Auth] is open.
 *
 * @internal
 */
#[CoversClass(RouteAccessListener::class)]
final class AuthGateTest extends TestCase
{
    #[Test]
    public function authenticatedUserReachesProtectedAction(): void
    {
        $response = $this->dispatch('secret', $this->loggedIn(), inertia: false, json: true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('secret', (string) $response->getBody());
    }

    #[Test]
    public function unauthenticatedJsonRequestGets401(): void
    {
        $response = $this->dispatch('secret', $this->loggedOut(), inertia: false, json: true);

        $this->assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function unauthenticatedBrowserVisitRedirectsToLogin(): void
    {
        $response = $this->dispatch('secret', $this->loggedOut(), inertia: false, json: false);

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function unauthenticatedInertiaRequestGets409Location(): void
    {
        $response = $this->dispatch('secret', $this->loggedOut(), inertia: true, json: false);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('X-Inertia-Location'));
    }

    #[Test]
    public function gateFailsClosedWhenNoAuthenticatorBound(): void
    {
        $response = $this->dispatch('secret', null, inertia: false, json: true);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringNotContainsString('secret', (string) $response->getBody());
    }

    #[Test]
    public function publicActionIsReachableWhileUnauthenticated(): void
    {
        $response = $this->dispatch('open', $this->loggedOut(), inertia: false, json: true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('open', (string) $response->getBody());
    }

    #[Test]
    public function classLevelAuthOfAParentControllerIsInherited(): void
    {
        $response = $this->dispatch('inherited', $this->loggedOut(), inertia: false, json: true, controller: InheritingGuardController::class);

        $this->assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function inheritedClassLevelAuthLetsAnAuthenticatedUserIn(): void
    {
        $response = $this->dispatch('inherited', $this->loggedIn(), inertia: false, json: true, controller: InheritingGuardController::class);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('inherited', (string) $response->getBody());
    }

    #[Test]
    public function methodLevelAuthStillWinsOverAnInheritedClassLevelOne(): void
    {
        $response = $this->dispatch('openOverride', $this->loggedOut(), inertia: false, json: true, controller: InheritingGuardController::class);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('open-override', (string) $response->getBody());
    }

    /**
     * @param class-string $controller
     */
    private function dispatch(string $action, ?AuthenticatorInterface $authenticator, bool $inertia, bool $json, string $controller = GatedController::class): ResponseInterface
    {
        $harness = KernelHarness::create()
            ->controller(GatedController::class)
            ->controller(InheritingGuardController::class)
            ->route($action, '/' . $action, [$controller, $action]);

        if ($authenticator instanceof AuthenticatorInterface) {
            $harness->authenticator($authenticator);
        } else {
            // The subject of the test that passes none is the runtime refusal
            // of a missing authenticator, which the boot check would refuse first.
            $harness->withoutAccessBootCheck();
        }

        $request = new ServerRequest('GET', '/' . $action);
        if ($inertia) {
            $request = $request->withHeader('X-Inertia', 'true');
        }
        if ($json) {
            $request = $request->withHeader('Accept', 'application/json');
        }

        return $harness->handle($request);
    }

    private function loggedIn(): SessionAuthenticator
    {
        $auth = new SessionAuthenticator(new ArraySession());
        $auth->login(42, ['name' => 'Ada']);

        return $auth;
    }

    private function loggedOut(): SessionAuthenticator
    {
        return new SessionAuthenticator(new ArraySession());
    }
}
