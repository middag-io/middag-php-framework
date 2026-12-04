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

use Closure;
use LogicException;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Component\Routing\Route;

/**
 * The cases of Symfony's own `HttpKernelTest` that apply to the kernel the
 * framework builds, run against the compiled kernel with the framework's
 * listeners in place: what Symfony guarantees about `HttpKernel` still holds
 * with them registered. Cases about `Kernel` bundles, the profiler, the
 * client-IP trust check and fragments do not apply here and are not mirrored.
 *
 * @internal
 */
#[CoversNothing]
final class HttpKernelParityTest extends TestCase
{
    #[Test]
    public function aControllerThatThrowsIsRethrownWhenNotCatching(): void
    {
        $boom = new RuntimeException('boom');
        $harness = $this->harness(static fn (): never => throw $boom);

        try {
            $harness->handleRequest(Request::create('/x'), false);
            self::fail('The exception should be rethrown.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame($boom, $runtimeException);
        }
    }

    #[Test]
    public function aControllerThatThrowsIsAnExceptionEventWhenCatching(): void
    {
        $harness = $this->harness(static fn (): never => throw new RuntimeException('boom'));
        $seen = [];
        $this->listen($harness, KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use (&$seen): void {
            $seen[] = $event->getThrowable()->getMessage();
        }, 100);

        $response = $harness->handleRequest(Request::create('/x'));

        self::assertSame(['boom'], $seen);
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    }

    #[Test]
    public function anExceptionListenerCanAnswerWithItsOwnResponse(): void
    {
        $harness = $this->harness(static fn (): never => throw new RuntimeException('boom'));
        $this->listen($harness, KernelEvents::EXCEPTION, static function (ExceptionEvent $event): void {
            $event->setResponse(new Response('handled', Response::HTTP_I_AM_A_TEAPOT));
        }, 100);

        $response = $harness->handleRequest(Request::create('/x'));

        self::assertSame(Response::HTTP_I_AM_A_TEAPOT, $response->getStatusCode());
        self::assertSame('handled', $response->getContent());
    }

    #[Test]
    public function anExceptionListenerCanReplaceTheThrowable(): void
    {
        $harness = $this->harness(static fn (): never => throw new RuntimeException('boom'));
        $this->listen($harness, KernelEvents::EXCEPTION, static function (ExceptionEvent $event): void {
            $event->setThrowable(new AccessDeniedHttpException('no'));
        }, 100);

        self::assertSame(Response::HTTP_FORBIDDEN, $harness->handleRequest(Request::create('/x'))->getStatusCode());
    }

    #[Test]
    public function anHttpExceptionKeepsItsStatusAndHeaders(): void
    {
        $harness = $this->harness(static fn (): never => throw new TooManyRequestsHttpException(30));

        $response = $harness->handleRequest(Request::create('/x'));

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        self::assertSame('30', $response->headers->get('Retry-After'));
    }

    #[Test]
    public function aMissingControllerIsANotFoundHttpException(): void
    {
        $harness = KernelHarness::create()->withRoute('x', new Route('/x'))->build();

        $this->expectException(NotFoundHttpException::class);
        $harness->handleRequest(Request::create('/x'), false);
    }

    #[Test]
    public function aClosureAndAStaticCallableAreControllers(): void
    {
        $closure = static fn (): Response => new Response('closure');
        $harness = KernelHarness::create()
            ->route('closure', '/closure', $closure)
            ->route('static', '/static', HttpKernelParityStatic::class . '::make')
            ->build();

        self::assertSame('closure', $harness->handleRequest(Request::create('/closure'))->getContent());
        self::assertSame('static', $harness->handleRequest(Request::create('/static'))->getContent());
    }

    #[Test]
    public function aNonResponseIsHandedToAViewListener(): void
    {
        $harness = $this->harness(static fn (): string => 'text');
        $this->listen($harness, KernelEvents::VIEW, static function (ViewEvent $event): void {
            $event->setResponse(new Response('view:' . $event->getControllerResult()));
        }, 100);

        self::assertSame('view:text', $harness->handleRequest(Request::create('/x'))->getContent());
    }

    #[Test]
    public function aNonResponseWithNoViewListenerIsALogicException(): void
    {
        $harness = $this->harness(static fn (): string => 'text');

        $this->expectException(LogicException::class);
        $harness->handleRequest(Request::create('/x'), false);
    }

    #[Test]
    public function aRequestListenerResponseSkipsTheControllerButNotTheResponseEvent(): void
    {
        $ran = false;
        $filtered = false;
        $harness = $this->harness(static function () use (&$ran): Response {
            $ran = true;

            return new Response('action');
        });
        $this->listen($harness, KernelEvents::REQUEST, static function (RequestEvent $event): void {
            $event->setResponse(new Response('early'));
        }, 300);
        $this->listen($harness, KernelEvents::RESPONSE, static function () use (&$filtered): void {
            $filtered = true;
        }, 0);

        self::assertSame('early', $harness->handleRequest(Request::create('/x'))->getContent());
        self::assertFalse($ran);
        self::assertTrue($filtered);
    }

    #[Test]
    public function anExceptionInARequestListenerIsHandled(): void
    {
        $harness = $this->harness(static fn (): Response => new Response('action'));
        $this->listen($harness, KernelEvents::REQUEST, static function (): never {
            throw new AccessDeniedHttpException('denied early');
        }, 300);

        self::assertSame(Response::HTTP_FORBIDDEN, $harness->handleRequest(Request::create('/x'))->getStatusCode());
    }

    #[Test]
    public function aControllerListenerCanReplaceTheController(): void
    {
        $harness = $this->harness(static fn (): Response => new Response('original'));
        $this->listen($harness, KernelEvents::CONTROLLER, static function (ControllerEvent $event): void {
            $event->setController(static fn (): Response => new Response('replaced'));
        }, 20);

        self::assertSame('replaced', $harness->handleRequest(Request::create('/x'))->getContent());
    }

    #[Test]
    public function aControllerArgumentsListenerCanChangeTheArguments(): void
    {
        $harness = KernelHarness::create()
            ->route('x', '/x/{name}', static fn (string $name): Response => new Response('hello ' . $name))
            ->build();
        $this->listen($harness, KernelEvents::CONTROLLER_ARGUMENTS, static function (ControllerArgumentsEvent $event): void {
            $event->setArguments(['changed']);
        }, 0);

        self::assertSame('hello changed', $harness->handleRequest(Request::create('/x/original'))->getContent());
    }

    #[Test]
    public function aResponseListenerCanReplaceTheResponse(): void
    {
        $harness = $this->harness(static fn (): Response => new Response('original'));
        $this->listen($harness, KernelEvents::RESPONSE, static function (ResponseEvent $event): void {
            $event->setResponse(new Response('filtered'));
        }, 100);

        self::assertSame('filtered', $harness->handleRequest(Request::create('/x'))->getContent());
    }

    #[Test]
    public function finishRequestIsDispatchedAndTheRequestStackIsPopped(): void
    {
        $harness = $this->harness(static fn (): Response => new Response('ok'));
        $finished = 0;
        $this->listen($harness, KernelEvents::FINISH_REQUEST, static function (FinishRequestEvent $event) use (&$finished): void {
            ++$finished;
        }, 0);

        $harness->handleRequest(Request::create('/x'));

        self::assertSame(1, $finished);
        self::assertNull($harness->container()->get('request_stack')->getCurrentRequest());
    }

    #[Test]
    public function theRequestStackHoldsTheRequestWhileTheControllerRuns(): void
    {
        $harness = $this->harness(static fn (): Response => new Response('ok'));
        $current = null;
        $this->listen($harness, KernelEvents::CONTROLLER, function (ControllerEvent $event) use (&$current, $harness): void {
            $current = $harness->container()->get('request_stack')->getCurrentRequest();
            self::assertSame($event->getRequest(), $current);
        }, 0);

        $request = Request::create('/x');
        $harness->handleRequest($request);

        self::assertSame($request, $current);
    }

    #[Test]
    public function aSubRequestIsHandledThroughTheSameKernel(): void
    {
        $harness = $this->harness(static fn (Request $request): Response => new Response($request->attributes->get('_controller') instanceof Closure ? 'sub' : 'none'));

        $response = $harness->kernel()->handle(Request::create('/x'), HttpKernelInterface::SUB_REQUEST);

        self::assertSame('sub', $response->getContent());
    }

    #[Test]
    public function terminateDispatchesTheTerminateEvent(): void
    {
        $harness = $this->harness(static fn (): Response => new Response('ok'));
        $terminated = null;
        $this->listen($harness, KernelEvents::TERMINATE, static function (TerminateEvent $event) use (&$terminated): void {
            $terminated = $event->getResponse()->getContent();
        }, 0);

        $request = Request::create('/x');
        $response = $harness->handleRequest($request);

        $kernel = $harness->kernel();
        self::assertInstanceOf(TerminableInterface::class, $kernel);
        $kernel->terminate($request, $response);

        self::assertSame('ok', $terminated);
    }

    private function harness(Closure $controller): KernelHarness
    {
        return KernelHarness::create()->route('x', '/x', $controller)->build();
    }

    private function listen(KernelHarness $harness, string $event, callable $listener, int $priority): void
    {
        $dispatcher = $harness->container()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener($event, $listener, $priority);
    }
}

/**
 * @internal
 */
final class HttpKernelParityStatic
{
    public static function make(): Response
    {
        return new Response('static');
    }
}
