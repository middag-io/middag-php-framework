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

use Middag\Framework\Http\Session\RequestSessionListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
#[CoversClass(RequestSessionListener::class)]
final class RequestSessionListenerTest extends TestCase
{
    #[Test]
    public function theMainRequestGetsTheSessionAndGetSessionWorks(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();

        (new RequestSessionListener($session))($this->event($request, HttpKernelInterface::MAIN_REQUEST));

        $this->assertTrue($request->hasSession());
        $this->assertSame($session, $request->getSession());
    }

    #[Test]
    public function itDoesNotStartTheSession(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();

        (new RequestSessionListener($session))($this->event($request, HttpKernelInterface::MAIN_REQUEST));

        $this->assertFalse($session->isStarted());
        $this->assertSame(0, $session->getUsageIndex());
    }

    #[Test]
    public function aSessionTheHostAlreadySetWins(): void
    {
        $host = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($host);

        (new RequestSessionListener(new Session(new MockArraySessionStorage())))($this->event($request, HttpKernelInterface::MAIN_REQUEST));

        $this->assertSame($host, $request->getSession());
    }

    #[Test]
    public function aSubRequestHasItsSessionToo(): void
    {
        $request = new Request();
        $session = new Session(new MockArraySessionStorage());

        (new RequestSessionListener($session))($this->event($request, HttpKernelInterface::SUB_REQUEST));

        $this->assertSame($session, $request->getSession());
    }

    #[Test]
    public function itRunsOnRequestAtThePriorityOfSymfonysSessionListener(): void
    {
        $attributes = (new ReflectionMethod(RequestSessionListener::class, '__invoke'))->getAttributes(AsEventListener::class);

        $this->assertCount(1, $attributes);
        $declared = $attributes[0]->newInstance();
        $this->assertSame(KernelEvents::REQUEST, $declared->event);
        $this->assertSame(128, $declared->priority);
    }

    private function event(Request $request, int $type): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type);
    }
}
