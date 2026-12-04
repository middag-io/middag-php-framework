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

use Middag\Framework\Http\Session\SaveSessionListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
#[CoversClass(SaveSessionListener::class)]
final class SaveSessionListenerTest extends TestCase
{
    #[Test]
    public function aStartedSessionIsSaved(): void
    {
        $storage = new MockArraySessionStorage();
        $session = new Session($storage);
        $session->set('a', 'b');
        $this->assertTrue($session->isStarted());

        (new SaveSessionListener($session))($this->event(HttpKernelInterface::MAIN_REQUEST));

        $this->assertFalse($session->isStarted(), 'save() closes the session');
    }

    #[Test]
    public function aSessionThatNeverStartedIsNotTouched(): void
    {
        $session = new Session(new MockArraySessionStorage());

        (new SaveSessionListener($session))($this->event(HttpKernelInterface::MAIN_REQUEST));

        $this->assertFalse($session->isStarted());
        $this->assertSame(0, $session->getUsageIndex());
    }

    #[Test]
    public function aSubRequestDoesNotSave(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('a', 'b');

        (new SaveSessionListener($session))($this->event(HttpKernelInterface::SUB_REQUEST));

        $this->assertTrue($session->isStarted());
    }

    #[Test]
    public function itRunsLastOnTheResponse(): void
    {
        $declared = (new ReflectionMethod(SaveSessionListener::class, '__invoke'))->getAttributes(AsEventListener::class)[0]->newInstance();

        $this->assertSame(KernelEvents::RESPONSE, $declared->event);
        $this->assertSame(-1001, $declared->priority);
    }

    private function event(int $type): ResponseEvent
    {
        return new ResponseEvent($this->createStub(HttpKernelInterface::class), new Request(), $type, new Response());
    }
}
