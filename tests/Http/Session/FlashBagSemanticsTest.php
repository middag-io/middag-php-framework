<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use Closure;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Session\FlashedErrors;
use Middag\Framework\Http\Session\FlashShareListener;
use Middag\Ui\Form\FormErrors;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Flash\AutoExpireFlashBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Flash is the Symfony `FlashBag`: `add()` appends, `all()` and `get()` read and
 * clear, `peek()` does not consume, and the sharing step turns `all()` into the
 * Inertia `flash` prop without starting a session for an anonymous request.
 *
 * @internal
 */
#[CoversClass(FlashShareListener::class)]
final class FlashBagSemanticsTest extends TestCase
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
    public function twoAddsOfALevelAreAList(): void
    {
        $session = $this->session();
        $bag = $session->getFlashBag();
        $bag->add('success', 'a');
        $bag->add('success', 'b');

        $this->assertSame(['success' => ['a', 'b']], $bag->all());
    }

    #[Test]
    public function peekDoesNotConsume(): void
    {
        $session = $this->session();
        $session->getFlashBag()->add('success', 'a');

        $this->assertSame(['a'], $session->getFlashBag()->peek('success'));
        $this->assertSame(['a'], $session->getFlashBag()->peek('success'));
        $this->assertSame(['success' => ['a']], $session->getFlashBag()->all());
        $this->assertSame([], $session->getFlashBag()->peek('success'), 'all() consumed it');
    }

    #[Test]
    public function theSharedPropIsFlashBagAllAsAListPerLevel(): void
    {
        $session = $this->session();
        $session->getFlashBag()->add('success', 'a');
        $session->getFlashBag()->add('success', 'b');
        $session->getFlashBag()->add('warning', 'w');

        $this->share($this->requestWithCookie($session));

        $prop = InertiaManager::getShared()['flash'];
        $this->assertInstanceOf(Closure::class, $prop);
        $this->assertCount(2, $session->getFlashBag()->peekAll(), 'nothing is read before a page asks');
        $flash = $prop();
        $this->assertSame('{"success":["a","b"],"warning":["w"]}', json_encode($flash, \JSON_THROW_ON_ERROR));
        $this->assertSame([], $session->getFlashBag()->peekAll(), 'and the page consumes the messages');
    }

    #[Test]
    public function theValidationErrorsAreSharedAndDeleted(): void
    {
        $session = $this->session();
        (new FlashedErrors($session))->flash(new FormErrors(['title' => 'Required']));

        $this->share($this->requestWithCookie($session));

        $this->assertSame('{"title":"Required"}', json_encode(InertiaManager::getShared()['errors'], \JSON_THROW_ON_ERROR));
        $this->assertFalse($session->has(FlashedErrors::DEFAULT_KEY));
    }

    #[Test]
    public function theErrorsKeyIsAnOption(): void
    {
        $session = $this->session();
        (new FlashedErrors($session, 'component_errors'))->flash(new FormErrors(['title' => 'Required']));

        $this->share($this->requestWithCookie($session), 'component_errors');

        $this->assertSame('{"title":"Required"}', json_encode(InertiaManager::getShared()['errors'], \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function noSessionIsStartedWithoutAPreviousSession(): void
    {
        $session = $this->session();
        $request = new Request();
        $request->setSession($session);

        $this->share($request);

        $this->assertFalse($session->isStarted());
        $this->assertSame(0, $session->getUsageIndex());
        $this->assertSame('{}', json_encode(InertiaManager::getShared()['flash'], \JSON_THROW_ON_ERROR));
        $this->assertSame('{}', json_encode(InertiaManager::getShared()['errors'], \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aRequestWithoutAnySessionSharesEmptyProps(): void
    {
        $this->share(new Request());

        $this->assertSame('{}', json_encode(InertiaManager::getShared()['flash'], \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aSubRequestSharesNothing(): void
    {
        (new FlashShareListener())(new RequestEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::SUB_REQUEST));

        $this->assertSame([], InertiaManager::getShared());
    }

    #[Test]
    public function theAutoExpireBagExpiresAfterOneRequestWhetherReadOrNot(): void
    {
        $storage = new MockArraySessionStorage();
        $session = new Session($storage, null, new AutoExpireFlashBag());
        $session->getFlashBag()->add('success', 'a');
        $session->save();

        // The next request: the message is displayed and not read.
        $storage->start();
        $this->assertSame(['a'], $session->getFlashBag()->peek('success'));
        $session->save();

        // The request after: it is gone, though nobody read it.
        $storage->start();
        $this->assertSame([], $session->getFlashBag()->peek('success'));
    }

    #[Test]
    public function theDefaultBagKeepsAMessageUntilItIsRead(): void
    {
        $storage = new MockArraySessionStorage();
        $session = new Session($storage, null, new FlashBag());
        $session->getFlashBag()->add('success', 'a');
        $session->save();

        $storage->start();
        $session->save();
        $storage->start();

        $this->assertSame(['a'], $session->getFlashBag()->get('success'));
    }

    #[Test]
    public function itRunsAfterTheSessionListenerAndBeforeTheRouter(): void
    {
        $declared = (new ReflectionMethod(FlashShareListener::class, '__invoke'))->getAttributes(AsEventListener::class)[0]->newInstance();

        $this->assertSame(KernelEvents::REQUEST, $declared->event);
        $this->assertSame(120, $declared->priority);
    }

    private function session(): Session
    {
        return new Session(new MockArraySessionStorage());
    }

    private function requestWithCookie(Session $session): Request
    {
        $request = new Request();
        $request->setSession($session);
        $request->cookies->set($session->getName(), 'previous');

        return $request;
    }

    private function share(Request $request, string $errorsKey = FlashedErrors::DEFAULT_KEY): void
    {
        (new FlashShareListener($errorsKey))(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    }
}
