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

use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Session\FlashShareListener;
use Middag\Framework\Http\Session\HostSession;
use Middag\Framework\Http\Session\RequestSessionListener;
use Middag\Framework\Tests\Http\Session\Fixture\ArrayHostSessionStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * With the host session closed (a web service call), the session listener
 * attaches no session, so nothing starts or saves it, and the flash listener
 * neither reads nor consumes the flash. With it open, both behave as before.
 *
 * @internal
 */
#[CoversClass(RequestSessionListener::class)]
#[CoversClass(FlashShareListener::class)]
final class HostSessionClosedListenersTest extends TestCase
{
    protected function tearDown(): void
    {
        InertiaManager::flush();
    }

    #[Test]
    public function theSessionIsNotAttachedWhenTheHostSessionIsClosed(): void
    {
        $storage = new ArrayHostSessionStorage();
        $storage->active = false;

        $session = new Session(new MockArraySessionStorage());
        $request = new Request();

        (new RequestSessionListener($session, $storage))($this->event($request));

        self::assertFalse($request->hasSession());
        self::assertFalse($session->isStarted());
        self::assertSame(0, $session->getUsageIndex());
    }

    #[Test]
    public function theSessionIsAttachedWhenTheHostSessionIsOpen(): void
    {
        $storage = new ArrayHostSessionStorage();
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();

        (new RequestSessionListener($session, $storage))($this->event($request));

        self::assertSame($session, $request->getSession());
    }

    #[Test]
    public function theFlashIsNeitherReadNorConsumedWhenTheHostSessionIsClosed(): void
    {
        $storage = new ArrayHostSessionStorage();
        $session = new HostSession($storage);
        $session->getFlashBag()->add('success', 'saved');
        $storage->active = false;

        $request = $this->requestWithPreviousSession($session);

        (new FlashShareListener(hostSession: $storage))($this->event($request));

        self::assertSame('{}', json_encode(InertiaManager::getShared()['flash'], \JSON_THROW_ON_ERROR));

        $storage->active = true;
        self::assertSame(['success' => ['saved']], $session->getFlashBag()->peekAll(), 'the flash waits for the next request with a session');
    }

    #[Test]
    public function theFlashIsSharedWhenTheHostSessionIsOpen(): void
    {
        $storage = new ArrayHostSessionStorage();
        $session = new HostSession($storage);
        $session->getFlashBag()->add('success', 'saved');

        (new FlashShareListener(hostSession: $storage))($this->event($this->requestWithPreviousSession($session)));

        self::assertSame('{"success":["saved"]}', json_encode(InertiaManager::getShared()['flash'](), \JSON_THROW_ON_ERROR));
    }

    private function requestWithPreviousSession(Session $session): Request
    {
        $request = new Request();
        $request->cookies->set($session->getName(), 'abc');
        $request->setSession($session);

        return $request;
    }

    private function event(Request $request): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
