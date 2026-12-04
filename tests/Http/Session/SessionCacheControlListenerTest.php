<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use Middag\Framework\Http\Session\SessionCacheControlListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The reference is Symfony's `AbstractSessionListenerTest`.
 *
 * @internal
 */
#[CoversClass(SessionCacheControlListener::class)]
final class SessionCacheControlListenerTest extends TestCase
{
    #[Test]
    public function aUsedSessionIsPrivateMustRevalidateMaxAgeZero(): void
    {
        $request = $this->requestWithSession($session = new Session(new MockArraySessionStorage()));
        $session->set('a', 'b');

        $response = $this->respond($request, new Response());

        $cache = $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', (string) $cache);
        $this->assertStringContainsString('must-revalidate', (string) $cache);
        $this->assertStringContainsString('max-age=0', (string) $cache);
        $this->assertNotNull($response->getExpires());
        $this->assertLessThanOrEqual(time(), $response->getExpires()->getTimestamp());
    }

    #[Test]
    public function maxAgeIsAlwaysZeroEvenWhenTheResponseCarriedALongerOne(): void
    {
        $request = $this->requestWithSession($session = new Session(new MockArraySessionStorage()));
        $session->get('a');
        $long = new Response();
        $long->setPublic();
        $long->setMaxAge(600);
        $long->setSharedMaxAge(600);

        $response = $this->respond($request, $long);

        $this->assertSame(0, $response->getMaxAge());
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
        $this->assertFalse($response->headers->hasCacheControlDirective('s-maxage'));
    }

    #[Test]
    public function anUnusedSessionLeavesTheResponseUntouched(): void
    {
        $request = $this->requestWithSession(new Session(new MockArraySessionStorage()));
        $original = new Response();
        $original->setPublic();
        $original->setMaxAge(600);

        $response = $this->respond($request, $original);

        $this->assertTrue($response->headers->hasCacheControlDirective('public'));
        $this->assertSame(600, $response->getMaxAge());
    }

    #[Test]
    public function aRequestWithoutASessionLeavesTheResponseUntouched(): void
    {
        $response = $this->respond(new Request(), (new Response())->setPublic());

        $this->assertTrue($response->headers->hasCacheControlDirective('public'));
    }

    #[Test]
    public function theOptOutHeaderIsHonouredAndAlwaysRemoved(): void
    {
        $request = $this->requestWithSession($session = new Session(new MockArraySessionStorage()));
        $session->set('a', 'b');
        $optOut = new Response();
        $optOut->setPublic();
        $optOut->setMaxAge(600);
        $optOut->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        $response = $this->respond($request, $optOut);

        $this->assertFalse($response->headers->has(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER));
        $this->assertTrue($response->headers->hasCacheControlDirective('public'));
        $this->assertSame(600, $response->getMaxAge());
    }

    #[Test]
    public function theOptOutHeaderIsRemovedWhenNothingWouldHaveBeenDone(): void
    {
        $response = new Response();
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        $this->assertFalse($this->respond(new Request(), $response)->headers->has(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER));
    }

    #[Test]
    public function aCsrfTokenAttributeMakesAResponseThatUsedNoSessionPrivate(): void
    {
        $request = new Request();
        $request->attributes->set(SessionCacheControlListener::CSRF_TOKEN_ATTRIBUTE, 'token');

        $response = $this->respond($request, (new Response())->setPublic());

        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    #[Test]
    public function aSessionThatIsNotASymfonySessionCountsWhenStarted(): void
    {
        $session = $this->createMock(SessionInterface::class);
        $session->method('isStarted')->willReturn(true);
        $request = new Request();
        $request->setSession($session);

        $this->assertTrue($this->respond($request, new Response())->headers->hasCacheControlDirective('private'));
    }

    #[Test]
    public function aSubRequestIsLeftAlone(): void
    {
        $request = $this->requestWithSession($session = new Session(new MockArraySessionStorage()));
        $session->set('a', 'b');

        $response = new Response();
        (new SessionCacheControlListener())(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::SUB_REQUEST, $response));

        $this->assertFalse($response->headers->hasCacheControlDirective('must-revalidate'));
    }

    #[Test]
    public function itRunsOnTheResponseAfterTheSaveStep(): void
    {
        $declared = (new ReflectionMethod(SessionCacheControlListener::class, '__invoke'))->getAttributes(AsEventListener::class)[0]->newInstance();

        $this->assertSame(KernelEvents::RESPONSE, $declared->event);
        $this->assertSame(-1000, $declared->priority);
    }

    private function requestWithSession(SessionInterface $session): Request
    {
        $request = new Request();
        $request->setSession($session);

        return $request;
    }

    private function respond(Request $request, Response $response): Response
    {
        (new SessionCacheControlListener())(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

        return $response;
    }
}
