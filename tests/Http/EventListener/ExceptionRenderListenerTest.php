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

use Middag\Framework\Exception\MiddagAuthorizationException;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\EventListener\ExceptionRenderListener;
use Middag\Framework\Http\Session\FlashedErrors;
use Middag\Framework\Tests\Http\EventListener\Support\KernelBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Throwable;

/**
 * The render listener: skips an event that has a response, hands the host
 * renderer the origin class with the resolved status and code, keeps routing
 * failures as HTTP exceptions, answers a bare 500 when the renderer throws, and
 * never lets a 5xx message reach the body without debug.
 *
 * @internal
 */
#[CoversClass(ExceptionRenderListener::class)]
final class ExceptionRenderListenerTest extends TestCase
{
    #[Test]
    public function itSkipsAnEventThatAlreadyHasAResponse(): void
    {
        $renderer = $this->recordingRenderer();
        $event = $this->event(new RuntimeException('x'));
        $event->setResponse(new Response('someone else', 418));

        (new ExceptionRenderListener($renderer))($event);

        self::assertSame([], $renderer->calls);
        self::assertSame('someone else', $event->getResponse()?->getContent());
    }

    #[Test]
    public function theHostRendererGetsTheOriginClassStatusAndCode(): void
    {
        $renderer = $this->recordingRenderer();
        $original = new MiddagAuthorizationException('Not yours');
        $wrapped = new HttpException(403, 'Forbidden', $original);

        $event = $this->event($wrapped);
        (new ExceptionRenderListener($renderer))($event);

        self::assertSame($original, $renderer->calls[0]['throwable']);
        self::assertSame(403, $renderer->calls[0]['status']);
        self::assertSame('forbidden', $renderer->calls[0]['code']);
        self::assertSame('Not yours', $renderer->calls[0]['message'], 'a typed origin is written for the user');
        self::assertSame(403, $event->getResponse()?->getStatusCode());
    }

    #[Test]
    public function aTypedClientErrorShowsItsMessageToTheHostRenderer(): void
    {
        $renderer = $this->recordingRenderer();
        (new ExceptionRenderListener($renderer))($this->event(new MiddagAuthorizationException('Not yours')));

        self::assertSame('Not yours', $renderer->calls[0]['message']);
    }

    #[Test]
    public function routingFailuresStayTheHttpException(): void
    {
        $renderer = $this->recordingRenderer();
        $notFound = new NotFoundHttpException('No route found', new ResourceNotFoundException('x'));
        $notAllowed = new MethodNotAllowedHttpException(['GET'], 'No route', new MethodNotAllowedException(['GET']));

        $listener = new ExceptionRenderListener($renderer);
        $listener($this->event($notFound));
        $event = $this->event($notAllowed);
        $listener($event);

        self::assertSame($notFound, $renderer->calls[0]['throwable']);
        self::assertSame($notAllowed, $renderer->calls[1]['throwable']);
        self::assertSame('GET', $event->getResponse()?->headers->get('Allow'));
        self::assertSame('method_not_allowed', $renderer->calls[1]['code']);
    }

    #[Test]
    public function aStatusBelow400CountsAs500(): void
    {
        $renderer = $this->recordingRenderer();
        $event = $this->event(new HttpException(200, 'ok?'));

        (new ExceptionRenderListener($renderer))($event);

        self::assertSame(500, $renderer->calls[0]['status']);
        self::assertSame('server_error', $renderer->calls[0]['code']);
        self::assertSame(500, $event->getResponse()?->getStatusCode());
    }

    #[Test]
    public function aFiveHundredMessageNeverReachesTheRendererWithoutDebug(): void
    {
        $renderer = $this->recordingRenderer();
        (new ExceptionRenderListener($renderer))($this->event(new RuntimeException('SQLSTATE secret')));
        (new ExceptionRenderListener($renderer, true))($this->event(new RuntimeException('SQLSTATE secret')));

        self::assertSame('Server Error', $renderer->calls[0]['message']);
        self::assertSame('SQLSTATE secret', $renderer->calls[1]['message'], 'debug is on only when the host passes true');
    }

    #[Test]
    public function aRendererThatThrowsIsAnswered500(): void
    {
        $renderer = new class implements ExceptionRendererInterface {
            public function render(Throwable $throwable, Request $request, int $statusCode, string $errorCode, string $message, bool $isJson): Response
            {
                throw new RuntimeException('renderer broke');
            }
        };

        $event = $this->event(new MiddagAuthorizationException('x'));
        (new ExceptionRenderListener($renderer))($event);

        self::assertSame(500, $event->getResponse()?->getStatusCode());
        self::assertSame('Server Error', $event->getResponse()->getContent());
    }

    #[Test]
    public function isJsonFollowsTheSingleDetection(): void
    {
        $renderer = $this->recordingRenderer();
        $listener = new ExceptionRenderListener($renderer);

        $listener($this->event(new RuntimeException('x'), Request::create('/', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])));
        $listener($this->event(new RuntimeException('x'), Request::create('/', server: ['HTTP_ACCEPT' => 'application/json'])));
        $listener($this->event(new RuntimeException('x'), Request::create('/')));
        $listener($this->event(new RuntimeException('x'), Request::create('/', server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])));

        self::assertSame([true, true, false, false], array_column($renderer->calls, 'isJson'));
    }

    #[Test]
    public function aBrowserValidationFailureIsFlashedAnd303ToTheReferer(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $listener = new ExceptionRenderListener($this->recordingRenderer());

        $request = Request::create('/form', 'POST', server: ['HTTP_REFERER' => 'http://localhost/form', 'HTTP_X_INERTIA_ERROR_BAG' => 'login']);
        $request->setSession($session);

        $event = $this->event(new MiddagValidationException('Invalid', ['email' => 'Required']), $request);
        $listener($event);

        self::assertSame(303, $event->getResponse()?->getStatusCode());
        self::assertSame('/form', $event->getResponse()->headers->get('Location'));
        self::assertSame(['error' => ['Invalid']], $session->getFlashBag()->all());
        self::assertSame('{"login":{"email":"Required"}}', json_encode((new FlashedErrors($session))->pull(), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function theErrorsKeyOfTheCompositionIsUsed(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $listener = new ExceptionRenderListener($this->recordingRenderer(), false, null, 'component_errors');
        $request = Request::create('/form', 'POST', server: ['HTTP_REFERER' => 'http://localhost/form']);
        $request->setSession($session);

        $listener($this->event(new MiddagValidationException('Invalid', ['email' => 'Required']), $request));

        self::assertTrue($session->has('component_errors'));
        self::assertFalse($session->has(FlashedErrors::DEFAULT_KEY));
    }

    #[Test]
    public function aBrowserValidationFailureWithoutASessionIsA422(): void
    {
        $listener = new ExceptionRenderListener($this->recordingRenderer());
        $event = $this->event(new MiddagValidationException('Invalid', ['email' => 'Required']), Request::create('/form', 'POST'));
        $listener($event);

        self::assertSame(422, $event->getResponse()?->getStatusCode());
    }

    #[Test]
    public function aJsonValidationFailureIsA422EnvelopeWithErrors(): void
    {
        $listener = new ExceptionRenderListener($this->recordingRenderer());
        $event = $this->event(new MiddagValidationException('Invalid', ['email' => 'Required']), Request::create('/form', 'POST', server: ['HTTP_ACCEPT' => 'application/json']));
        $listener($event);

        $body = json_decode((string) $event->getResponse()?->getContent(), true);
        self::assertSame(422, $event->getResponse()->getStatusCode());
        self::assertSame(['success' => false, 'error' => 'validation_failed', 'message' => 'Invalid', 'errors' => ['email' => 'Required']], $body);
    }

    #[Test]
    public function itRunsInsideAKernelAtThePriorityTheDecisionFixes(): void
    {
        $builder = (new KernelBuilder())
            ->route('x', '/x', static function (): never {
                throw new MiddagAuthorizationException('no');
            })
            ->withErrorPipeline();

        $response = $builder->build()->handle(Request::create('/x'), HttpKernelInterface::MAIN_REQUEST, true);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(-64, $builder->dispatcher->getListenerPriority('kernel.exception', $builder->dispatcher->getListeners('kernel.exception')[2]));
    }

    private function event(Throwable $throwable, ?Request $request = null): ExceptionEvent
    {
        $kernel = new HttpKernel(new EventDispatcher(), new ControllerResolver(), null, new ArgumentResolver());

        return new ExceptionEvent($kernel, $request ?? Request::create('/'), HttpKernelInterface::MAIN_REQUEST, $throwable);
    }

    private function recordingRenderer(): object
    {
        return new class implements ExceptionRendererInterface {
            /** @var list<array{throwable: Throwable, status: int, code: string, message: string, isJson: bool}> */
            public array $calls = [];

            public function render(Throwable $throwable, Request $request, int $statusCode, string $errorCode, string $message, bool $isJson): Response
            {
                $this->calls[] = ['throwable' => $throwable, 'status' => $statusCode, 'code' => $errorCode, 'message' => $message, 'isJson' => $isJson];

                return new Response($message, $statusCode);
            }
        };
    }
}
