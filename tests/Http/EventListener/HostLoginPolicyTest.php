<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\EventListener;

use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\Security\Contract\HostLoginPolicyInterface;
use Middag\Framework\Http\Security\TargetPath;
use Middag\Framework\Tests\Http\EventListener\Support\RecordingLoginPolicy;
use Middag\Framework\Tests\Http\Fixture\AccessMatrixController;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCapabilityChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The host's login policy, read by the access listener on every request: it can
 * require a login on a route the gate granted, and it remembers the page to go
 * back to instead of the framework's target path. Without it nothing changes.
 *
 * @internal
 */
#[CoversClass(RouteAccessListener::class)]
final class HostLoginPolicyTest extends TestCase
{
    #[Test]
    public function aPolicyThatRequiresLoginTurnsAGrantedPublicRouteIntoALoginRedirect(): void
    {
        $policy = new RecordingLoginPolicy(true);
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('/opt-out-action', 'GET');
        $request->setSession($session);

        $response = $this->harness('optOut', $policy)->handleRequest($request);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/login', $response->headers->get('Location'));
        self::assertSame(['/opt-out-action'], $policy->remembered);
        self::assertNull(TargetPath::peek($session), 'the policy, not the framework, keeps the target');
    }

    #[Test]
    public function aPolicyThatRequiresNoLoginIsAskedOnEveryRequestAndGrants(): void
    {
        $policy = new RecordingLoginPolicy(false);
        $harness = $this->harness('optOut', $policy);

        self::assertSame(200, $harness->handleRequest(Request::create('/opt-out-action'))->getStatusCode());
        self::assertSame(200, $harness->handleRequest(Request::create('/opt-out-action'))->getStatusCode());
        self::assertSame(2, $policy->asked);
        self::assertSame([], $policy->remembered);
    }

    #[Test]
    public function aGateRefusalRemembersTheTargetThroughThePolicy(): void
    {
        $policy = new RecordingLoginPolicy(false);
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('/login-action?tab=2', 'GET');
        $request->setSession($session);

        $response = $this->harness('login', $policy, new StubAuthenticator(false))->handleRequest($request);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame(['/login-action?tab=2'], $policy->remembered);
        self::assertNull(TargetPath::peek($session));
    }

    #[Test]
    public function aPostSentToTheLoginRemembersNoTarget(): void
    {
        $policy = new RecordingLoginPolicy(true);

        $response = $this->harness('optOut', $policy)->handleRequest(Request::create('/opt-out-action', 'POST'));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame([], $policy->remembered, 'TargetPath saves only a safe method; the policy is held to the same rule');
    }

    #[Test]
    public function aNonInertiaXhrIsRefusedWith401AndRemembersNoTarget(): void
    {
        $policy = new RecordingLoginPolicy(true);
        $request = Request::create('/opt-out-action');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        $response = $this->harness('optOut', $policy)->handleRequest($request);

        self::assertSame(401, $response->getStatusCode(), 'an XHR is refused before any login redirect');
        self::assertSame([], $policy->remembered);
    }

    #[Test]
    public function theRememberedTargetIsTheLocalPathNeverTheHostFromTheHostHeader(): void
    {
        $policy = new RecordingLoginPolicy(true);
        $request = Request::create('/opt-out-action?tab=1');
        $request->headers->set('Host', 'attacker.example');

        $this->harness('optOut', $policy)->handleRequest($request);

        self::assertSame(['/opt-out-action?tab=1'], $policy->remembered);
        self::assertSame(['/opt-out-action?tab=1'], $policy->targets);
    }

    #[Test]
    public function aPolicyThatRequiresLoginAnswersAJsonClientWith401(): void
    {
        $request = Request::create('/opt-out-action');
        $request->headers->set('Accept', 'application/json');

        self::assertSame(401, $this->harness('optOut', new RecordingLoginPolicy(true))->handleRequest($request)->getStatusCode());
    }

    #[Test]
    public function withoutAPolicyThePublicRouteIsGrantedAsBefore(): void
    {
        self::assertSame(200, $this->harness('optOut', null)->handleRequest(Request::create('/opt-out-action'))->getStatusCode());
    }

    private function harness(string $action, ?HostLoginPolicyInterface $policy, ?AuthenticatorInterface $authenticator = null): KernelHarness
    {
        $path = '/' . strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $action)) . '-action';
        $harness = KernelHarness::create()
            ->controller(AccessMatrixController::class)
            ->route($action, $path, [AccessMatrixController::class, $action])
            ->service(AuthenticatorInterface::class, $authenticator ?? new StubAuthenticator(true))
            ->service(CapabilityCheckerInterface::class, new StubCapabilityChecker());

        if ($policy instanceof HostLoginPolicyInterface) {
            $harness->service(HostLoginPolicyInterface::class, $policy);
        }

        return $harness->build();
    }
}
