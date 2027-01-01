<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Security;

use Closure;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Tests\Http\Support\CsrfHarness;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCsrfVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfToken;

/**
 * The token is shared after the gate accepted the request, once, for every
 * route that did not opt out, and never for a route that did.
 *
 * @internal
 */
#[CoversClass(CsrfTokenShareListener::class)]
final class CsrfTokenShareListenerTest extends TestCase
{
    protected function setUp(): void
    {
        InertiaManager::flush();
    }

    protected function tearDown(): void
    {
        InertiaManager::flush();
    }

    #[Test]
    public function itSubscribesToKernelControllerBelowTheGate(): void
    {
        $attributes = (new ReflectionMethod(CsrfTokenShareListener::class, '__invoke'))->getAttributes(AsEventListener::class);

        self::assertCount(1, $attributes);
        $declared = $attributes[0]->newInstance();
        self::assertSame(KernelEvents::CONTROLLER, $declared->event);
        self::assertSame(118, $declared->priority);
    }

    #[Test]
    public function theTokenIsSharedAsThePropAndTheRequestAttributeOnce(): void
    {
        $verifier = $this->countingVerifier();
        $request = Request::create('/page');

        $this->dispatch($verifier, $request, static fn (): Response => new Response());

        self::assertSame(['middag'], $verifier->asked, 'asked once, with the default id');
        self::assertSame('token-1', InertiaManager::getShared()['csrfToken']);
        self::assertSame('token-1', $request->attributes->get('_middag_csrf_token'));
    }

    #[Test]
    public function theTokenIdOfTheRouteIsUsed(): void
    {
        $verifier = $this->countingVerifier();

        $this->dispatch($verifier, Request::create('/page'), #[Csrf(id: 'delete_user')] static fn (): Response => new Response());

        self::assertSame(['delete_user'], $verifier->asked);
    }

    #[Test]
    public function aRouteThatOptedOutNeverGetsAToken(): void
    {
        $verifier = $this->countingVerifier();
        $request = Request::create('/hook', 'POST');

        $this->dispatch($verifier, $request, #[Csrf(disabled: true)] static fn (): Response => new Response());

        self::assertSame([], $verifier->asked);
        self::assertArrayHasKey('csrfToken', InertiaManager::getShared());
        self::assertNull(InertiaManager::getShared()['csrfToken'], 'the prop is present and null');
        self::assertFalse($request->attributes->has('_middag_csrf_token'));
    }

    #[Test]
    public function aRouteThatOptedOutNeverOpensTheSession(): void
    {
        $harness = new CsrfHarness();
        $request = $harness->request('POST');

        $this->dispatch($harness->verifier, $request, #[Csrf(disabled: true)] static fn (): Response => new Response());

        self::assertFalse($harness->session->isStarted());
    }

    #[Test]
    public function aSubRequestIsIgnored(): void
    {
        $verifier = $this->countingVerifier();

        $this->dispatch($verifier, Request::create('/fragment'), static fn (): Response => new Response(), HttpKernelInterface::SUB_REQUEST);

        self::assertSame([], $verifier->asked);
        self::assertArrayNotHasKey('csrfToken', InertiaManager::getShared(), 'a sub-request shares nothing, like the flash listener');
    }

    #[Test]
    public function aControllerThatCannotBeReadSharesANullToken(): void
    {
        InertiaManager::share('csrfToken', 'left-over');
        $verifier = $this->countingVerifier();

        $this->dispatch($verifier, Request::create('/page'), #[Auth(login: false, capabilities: ['x'])] static fn (): Response => new Response());

        self::assertSame([], $verifier->asked);
        self::assertArrayHasKey('csrfToken', InertiaManager::getShared());
        self::assertNull(InertiaManager::getShared()['csrfToken']);
    }

    #[Test]
    public function aPublicPageOpensNoSessionForAVisitorWithoutOne(): void
    {
        $harness = new CsrfHarness();
        $request = $this->withoutSession($harness);

        $this->dispatch($harness->verifier, $request, #[Auth(login: false)] static fn (): Response => new Response());

        $prop = InertiaManager::getShared()['csrfToken'];
        self::assertInstanceOf(Closure::class, $prop);
        self::assertNull($prop());
        self::assertFalse($harness->session->isStarted());
        self::assertFalse($request->attributes->has('_middag_csrf_token'), 'so no cookie either');
    }

    #[Test]
    public function aPageWhoseActionOpenedTheSessionIsWrittenWithAToken(): void
    {
        $harness = new CsrfHarness();
        $request = $this->withoutSession($harness);

        $this->dispatch($harness->verifier, $request, #[Auth(login: false)] static fn (): Response => new Response());
        $harness->session->set('language', 'pt');

        $prop = InertiaManager::getShared()['csrfToken'];
        self::assertInstanceOf(Closure::class, $prop);
        self::assertTrue($harness->factory->manager($request)->isTokenValid(new CsrfToken('middag', (string) $prop())));
    }

    #[Test]
    public function aPageThatAsksForLoginAndTheVerifierOfAHostKeepTheToken(): void
    {
        $harness = new CsrfHarness();
        $this->dispatch($harness->verifier, $this->withoutSession($harness), static fn (): Response => new Response());
        self::assertIsString(InertiaManager::getShared()['csrfToken']);

        $host = $this->countingVerifier();
        $this->dispatch($host, $this->withoutSession(new CsrfHarness()), #[Auth(login: false)] static fn (): Response => new Response());
        self::assertSame(['middag'], $host->asked);
        self::assertSame('token-1', InertiaManager::getShared()['csrfToken']);
    }

    #[Test]
    public function aPublicPageSharesTheTokenWithAVisitorThatHasASession(): void
    {
        $harness = new CsrfHarness();
        $request = $harness->request('GET', CsrfHarness::ORIGIN . '/contact');

        $this->dispatch($harness->verifier, $request, #[Auth(login: false)] static fn (): Response => new Response());

        $shared = InertiaManager::getShared()['csrfToken'] ?? null;
        self::assertIsString($shared);
        self::assertNotSame('', $shared);
        self::assertSame($shared, $request->attributes->get('_middag_csrf_token'));
        self::assertTrue($harness->storage->hasToken('https-middag'));
    }

    #[Test]
    public function aRefusedRequestNeverReachesTheListener(): void
    {
        $verifier = $this->countingVerifier();
        $gate = new AccessGate(new StubAuthenticator(false), null, AccessDefault::RequireLogin, null, $verifier);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::CONTROLLER, new RouteAccessListener($gate, new AccessRequirementReader(), new StubAuthenticator(false)), 128);
        $dispatcher->addListener(KernelEvents::CONTROLLER, new CsrfTokenShareListener($verifier, new AccessRequirementReader()), 118);

        $request = Request::create('/secret');
        $request->attributes->set('_controller', static fn (): Response => new Response());

        $response = (new HttpKernel($dispatcher, new ControllerResolver(), null, new ArgumentResolver()))->handle($request, HttpKernelInterface::MAIN_REQUEST, false);

        self::assertSame(303, $response->getStatusCode(), 'the login redirect');
        self::assertSame([], $verifier->asked);
        self::assertArrayNotHasKey('csrfToken', InertiaManager::getShared());
    }

    private function dispatch(CsrfTokenVerifierInterface $verifier, Request $request, callable $controller, int $type = HttpKernelInterface::MAIN_REQUEST): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, $type);

        $gate = new AccessGate(new StubAuthenticator(true), null, AccessDefault::RequireLogin, null, $verifier);
        (new CsrfTokenShareListener($verifier, new AccessRequirementReader(), $gate))($event);
    }

    private function withoutSession(CsrfHarness $harness): Request
    {
        $request = $harness->request('GET', CsrfHarness::ORIGIN . '/contact');
        $request->cookies->replace();

        return $request;
    }

    private function countingVerifier(): StubCsrfVerifier
    {
        return new StubCsrfVerifier();
    }
}
