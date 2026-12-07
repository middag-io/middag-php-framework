<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Inertia;

use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\XsrfCookieListener;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Tests\Http\Support\CsrfHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The `XSRF-TOKEN` cookie of the Inertia layer: Symfony's `Cookie`, `Secure` by
 * `isSecure()`, readable by script, the options of the session cookie, the
 * same masked value as the prop, and never the stored token.
 *
 * @internal
 */
#[CoversClass(XsrfCookieListener::class)]
final class XsrfCookieListenerTest extends TestCase
{
    protected function setUp(): void
    {
        InertiaManager::flush();
    }

    protected function tearDown(): void
    {
        InertiaManager::flush();
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
    }

    #[Test]
    public function itSubscribesToKernelResponseAtPriorityMinus100(): void
    {
        $attributes = (new ReflectionMethod(XsrfCookieListener::class, '__invoke'))->getAttributes(AsEventListener::class);

        self::assertCount(1, $attributes);
        $declared = $attributes[0]->newInstance();
        self::assertSame(KernelEvents::RESPONSE, $declared->event);
        self::assertSame(-100, $declared->priority);
    }

    #[Test]
    public function theCookieIsReadableBySecureOnHttpsAndLaxOnTheRootPath(): void
    {
        $cookie = $this->cookieFor(Request::create('https://app.example.test/page'), 'abc');

        self::assertSame('XSRF-TOKEN', $cookie->getName());
        self::assertFalse($cookie->isHttpOnly(), 'the client script reads it');
        self::assertTrue($cookie->isSecure());
        self::assertSame('lax', $cookie->getSameSite());
        self::assertSame('/', $cookie->getPath());
        self::assertSame(0, $cookie->getExpiresTime(), 'a session cookie');
        self::assertNull($cookie->getDomain());
    }

    #[Test]
    public function secureFollowsIsSecureNotTheScheme(): void
    {
        self::assertFalse($this->cookieFor(Request::create('http://app.example.test/page'), 'abc')->isSecure(), 'not on HTTP');

        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_PROTO);
        $behindProxy = Request::create('http://app.example.test/page', server: ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https']);
        self::assertTrue($this->cookieFor($behindProxy, 'abc')->isSecure(), 'behind a trusted proxy');

        $untrusted = Request::create('http://app.example.test/page', server: ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https']);
        self::assertFalse($this->cookieFor($untrusted, 'abc')->isSecure(), 'a header from an untrusted proxy counts for nothing');
    }

    #[Test]
    public function pathAndSameSiteComeFromTheOptionsOfTheSessionCookie(): void
    {
        $cookie = $this->cookieFor(Request::create('https://app.example.test/app/page'), 'abc', new XsrfCookieListener('/app', Cookie::SAMESITE_STRICT));

        self::assertSame('/app', $cookie->getPath());
        self::assertSame('strict', $cookie->getSameSite());
    }

    #[Test]
    public function domainAndAForcedSecureComeFromTheOptionsOfTheSessionCookie(): void
    {
        $plain = Request::create('http://app.example.test/page');

        $forced = $this->cookieFor($plain, 'abc', new XsrfCookieListener('/', Cookie::SAMESITE_LAX, 'example.test', true));
        self::assertSame('example.test', $forced->getDomain());
        self::assertTrue($forced->isSecure(), 'secure: true forces Secure on plain http');

        $never = $this->cookieFor(Request::create('https://app.example.test/page'), 'abc', new XsrfCookieListener('/', Cookie::SAMESITE_LAX, null, false));
        self::assertNull($never->getDomain());
        self::assertFalse($never->isSecure(), 'secure: false never sets Secure');
    }

    #[Test]
    public function theNameIsXsrfTokenUnlessTheCompositionGivesAnother(): void
    {
        self::assertSame('XSRF-TOKEN', $this->cookieFor(Request::create('https://app.example.test/page'), 'abc')->getName(), 'the name the axios client reads');

        $response = $this->respond(Request::create('https://app.example.test/page'), 'abc', new XsrfCookieListener(name: 'BILLING-XSRF-TOKEN'));

        self::assertSame(['BILLING-XSRF-TOKEN'], array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies()));
    }

    #[Test]
    public function theValueIsUrlEncodedByTheCookie(): void
    {
        $request = Request::create('https://app.example.test/page');
        $value = 'a.b+c/d=e';
        $response = $this->respond($request, $value);

        $header = $response->headers->get('Set-Cookie');
        self::assertIsString($header);
        self::assertStringContainsString('XSRF-TOKEN=a.b%2Bc%2Fd%3De', $header);
        self::assertSame($value, $response->headers->getCookies()[0]->getValue());
    }

    #[Test]
    public function thereIsOneCookieEvenWhenTheListenerRunsTwice(): void
    {
        $request = Request::create('https://app.example.test/page');
        $request->attributes->set('_middag_csrf_token', 'first');

        $response = new Response();
        $listener = new XsrfCookieListener();

        $listener(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $request->attributes->set('_middag_csrf_token', 'second');
        $listener(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertCount(1, $response->headers->getCookies());
        self::assertSame('second', $response->headers->getCookies()[0]->getValue());
    }

    #[Test]
    public function noCookieWithoutTheTokenAttributeOrOnASubRequest(): void
    {
        $listener = new XsrfCookieListener();
        $kernel = $this->createStub(HttpKernelInterface::class);

        $without = new Response();
        $listener(new ResponseEvent($kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST, $without));
        self::assertSame([], $without->headers->getCookies());

        $request = Request::create('/');
        $request->attributes->set('_middag_csrf_token', 'abc');

        $sub = new Response();
        $listener(new ResponseEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST, $sub));
        self::assertSame([], $sub->headers->getCookies());
    }

    #[Test]
    public function theCookieCarriesTheMaskedValueOfThePropAndNeverTheStoredToken(): void
    {
        $harness = new CsrfHarness();
        $share = new CsrfTokenShareListener($harness->verifier, new AccessRequirementReader());
        $cookies = [];
        $props = [];

        foreach ([1, 2] as $_) {
            $request = $harness->request('GET', CsrfHarness::ORIGIN . '/page');
            $share(new ControllerEvent($this->createStub(HttpKernelInterface::class), static fn (): Response => new Response(), $request, HttpKernelInterface::MAIN_REQUEST));
            $props[] = InertiaManager::getShared()['csrfToken'];

            $response = new Response();
            (new XsrfCookieListener())(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));
            $cookies[] = $response->headers->getCookies()[0]->getValue();
        }

        self::assertSame($props, $cookies, 'the cookie carries the value of the prop');
        self::assertNotSame($cookies[0], $cookies[1], 'two renders give two different cookies');

        $stored = $harness->storage->getToken('https-middag');

        foreach ($cookies as $value) {
            self::assertNotSame($stored, $value, 'the cookie value is never the stored token');
            $echo = $harness->request('POST');
            $echo->headers->set('X-XSRF-TOKEN', $value);
            self::assertTrue($harness->verifier->isRequestValid($echo, 'middag'), 'both validate');
        }
    }

    private function cookieFor(Request $request, string $token, ?XsrfCookieListener $listener = null): Cookie
    {
        return $this->respond($request, $token, $listener)->headers->getCookies()[0];
    }

    private function respond(Request $request, string $token, ?XsrfCookieListener $listener = null): Response
    {
        $request->attributes->set('_middag_csrf_token', $token);
        $response = new Response();

        ($listener ?? new XsrfCookieListener())(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

        return $response;
    }
}
