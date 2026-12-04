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

use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\EventListener\WrappedExceptionUnwrapListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Throwable;

/**
 * A command bus wraps every handler exception; the listener peels it so the
 * exception the handler threw reaches the error listener.
 *
 * @internal
 */
#[CoversClass(WrappedExceptionUnwrapListener::class)]
final class WrappedExceptionUnwrapListenerTest extends TestCase
{
    #[Test]
    public function aWrappedTypedExceptionIsUnwrapped(): void
    {
        $inner = new MiddagNotFoundException('no such thing');

        self::assertSame($inner, $this->unwrap($this->wrap($inner)));
    }

    #[Test]
    public function theHighestStatusWinsAndAnythingNonHttpCountsAs500(): void
    {
        $notFound = new MiddagNotFoundException('a');
        $plain = new RuntimeException('b');
        $forbidden = new AccessDeniedHttpException('c');

        self::assertSame($plain, $this->unwrap($this->wrap($notFound, $plain, $forbidden)));
        self::assertSame($notFound, $this->unwrap($this->wrap($forbidden, $notFound)));
    }

    #[Test]
    public function aTieGoesToTheFirstInHandlerOrder(): void
    {
        $first = new MiddagValidationException('first');
        $second = new MiddagValidationException('second');

        self::assertSame($first, $this->unwrap($this->wrap($first, $second)));
    }

    #[Test]
    public function aNestedBusIsPeeled(): void
    {
        $inner = new MiddagNotFoundException('deep');
        $nested = $this->wrap($inner);

        self::assertSame($inner, $this->unwrap($this->wrap($nested)));
    }

    #[Test]
    public function aThrowableThatIsNotAWrapperIsLeftAlone(): void
    {
        $plain = new RuntimeException('x');

        self::assertSame($plain, $this->unwrap($plain));
    }

    private function wrap(Throwable ...$failures): HandlerFailedException
    {
        return new HandlerFailedException(new Envelope(new stdClass()), $failures);
    }

    private function unwrap(Throwable $throwable): Throwable
    {
        $kernel = new HttpKernel(new EventDispatcher(), new ControllerResolver(), null, new ArgumentResolver());
        $event = new ExceptionEvent($kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST, $throwable);

        (new WrappedExceptionUnwrapListener())($event);

        return $event->getThrowable();
    }
}
