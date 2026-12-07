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

use Closure;
use JsonSerializable;
use LogicException;
use Middag\Framework\Http\Contract\RequestHandlingInterface;
use Middag\Framework\Http\EventListener\ControllerLifecycleListener;
use Middag\Framework\Http\EventListener\ControllerResultListener;
use Middag\Framework\Http\EventListener\RefuseController;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Framework\Tests\Http\EventListener\Support\KernelBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\Exception\ControllerDoesNotReturnResponseException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * `kernel.view` and `kernel.controller` listeners that need no collaborator:
 * the controller result, the controller lifecycle and the refusal helper.
 *
 * @internal
 */
#[CoversClass(ControllerResultListener::class)]
#[CoversClass(ControllerLifecycleListener::class)]
#[CoversClass(RefuseController::class)]
final class ControllerListenersTest extends TestCase
{
    #[Test]
    #[DataProvider('jsonResults')]
    public function arraysAndObjectsBecomeJson(mixed $result, string $expected): void
    {
        $response = $this->handleResult(static fn (): mixed => $result);

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame($expected, $response->getContent());
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function jsonResults(): iterable
    {
        yield 'array' => [['a' => 1], '{"a":1}'];

        yield 'list' => [[1, 2], '[1,2]'];

        yield 'JsonSerializable' => [new class implements JsonSerializable {
            public function jsonSerialize(): array
            {
                return ['from' => 'jsonSerialize'];
            }
        }, '{"from":"jsonSerialize"}'];

        yield 'plain object' => [(object) ['name' => 'x'], '{"name":"x"}'];
    }

    #[Test]
    #[DataProvider('unhandledResults')]
    public function nullAndScalarsAreNotHandled(mixed $result): void
    {
        $this->expectException(ControllerDoesNotReturnResponseException::class);

        $this->handleResult(static fn (): mixed => $result);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unhandledResults(): iterable
    {
        yield 'null' => [null];

        yield 'string' => ['text'];

        yield 'int' => [1];

        yield 'float' => [1.5];

        yield 'bool' => [true];
    }

    #[Test]
    public function anInertiaResponseWithoutConfigurationIsALogicException(): void
    {
        $builder = (new KernelBuilder())->route('x', '/x', static fn (Request $request): InertiaResponse => new InertiaResponse('Orders/Index', ['secret' => 'not-json'], $request))->withViewListener();

        try {
            $builder->build()->handle(Request::create('/x'), HttpKernelInterface::MAIN_REQUEST, false);
            self::fail('An Inertia response without Inertia configuration must not become a response.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('the kernel has no Inertia configuration', $logicException->getMessage());
            self::assertStringNotContainsString('not-json', $logicException->getMessage());
        }
    }

    #[Test]
    public function theListenerRefusesAnInertiaResultBeforeSettingAResponse(): void
    {
        $request = Request::create('/x');
        $kernel = new HttpKernel(new EventDispatcher(), new ControllerResolver(), null, new ArgumentResolver());
        $event = new ViewEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new InertiaResponse('Orders/Index', [], $request));

        try {
            (new ControllerResultListener())($event);
            self::fail('The listener must refuse an Inertia response.');
        } catch (LogicException) {
            self::assertFalse($event->hasResponse(), 'no JSON response is set');
        }
    }

    #[Test]
    public function theLifecycleListenerHandsTheRequestToAControllerObject(): void
    {
        $controller = new class implements RequestHandlingInterface {
            public ?Request $request = null;

            public function setRequest(Request $request): void
            {
                $this->request = $request;
            }

            public function preHandle(): void {}

            public function handle(): void {}

            public function action(): Response
            {
                return new Response('ok');
            }
        };

        $builder = (new KernelBuilder())->route('x', '/x', 'placeholder');
        $builder->routes->get('x')?->setDefault('_controller', [$controller, 'action']);
        $builder->dispatcher->addListener(KernelEvents::CONTROLLER, new ControllerLifecycleListener(), 40);

        $request = Request::create('/x');
        $builder->build()->handle($request, HttpKernelInterface::MAIN_REQUEST, false);

        self::assertSame($request, $controller->request);
    }

    #[Test]
    public function aControllerThatIsNotARequestHandlerIsLeftAlone(): void
    {
        $event = $this->controllerEvent(static fn (): Response => new Response());

        $this->expectNotToPerformAssertions();

        (new ControllerLifecycleListener())($event);
    }

    #[Test]
    public function refuseControllerReplacesTheActionAndStopsPropagation(): void
    {
        $event = $this->controllerEvent([new class {
            public function action(string $needsAnArgument): Response
            {
                return new Response('action');
            }
        }, 'action']);
        $later = false;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::CONTROLLER, static function (ControllerEvent $event): void {
            RefuseController::apply($event, new Response('refused', 403));
        }, 64);
        $dispatcher->addListener(KernelEvents::CONTROLLER, static function () use (&$later): void {
            $later = true;
        }, 40);

        $dispatcher->dispatch($event, KernelEvents::CONTROLLER);

        self::assertTrue($event->isPropagationStopped());
        self::assertFalse($later);
        $controller = $event->getController();
        self::assertSame('refused', $controller()->getContent());
        self::assertSame([], (new ArgumentResolver())->getArguments(Request::create('/'), $controller), 'the original action argument is never resolved');
    }

    #[Test]
    public function aSharedControllerGetsTheParentRequestBackWhenASubRequestFinishes(): void
    {
        $controller = new LifecycleRecordingController();
        $listener = new ControllerLifecycleListener();
        $kernel = new HttpKernel(new EventDispatcher(), new ControllerResolver(), null, new ArgumentResolver());
        $parent = Request::create('/parent');
        $child = Request::create('/child');

        $listener(new ControllerEvent($kernel, [$controller, 'action'], $parent, HttpKernelInterface::MAIN_REQUEST));
        $listener(new ControllerEvent($kernel, [$controller, 'action'], $child, HttpKernelInterface::SUB_REQUEST));
        self::assertSame($child, $controller->request);

        $listener->restore(new FinishRequestEvent($kernel, $child, HttpKernelInterface::SUB_REQUEST));

        self::assertSame($parent, $controller->request);
    }

    #[Test]
    public function aNewMainRequestIsNotRestoredToTheOneBefore(): void
    {
        $controller = new LifecycleRecordingController();
        $listener = new ControllerLifecycleListener();
        $kernel = new HttpKernel(new EventDispatcher(), new ControllerResolver(), null, new ArgumentResolver());
        $first = Request::create('/first');
        $second = Request::create('/second');

        $listener(new ControllerEvent($kernel, [$controller, 'action'], $first, HttpKernelInterface::MAIN_REQUEST));
        $listener(new ControllerEvent($kernel, [$controller, 'action'], $second, HttpKernelInterface::MAIN_REQUEST));
        $listener->restore(new FinishRequestEvent($kernel, $second, HttpKernelInterface::MAIN_REQUEST));

        self::assertSame($second, $controller->request);
    }

    private function handleResult(callable $controller): Response
    {
        $builder = (new KernelBuilder())->route('x', '/x', Closure::fromCallable($controller))->withViewListener();

        return $builder->build()->handle(Request::create('/x'), HttpKernelInterface::MAIN_REQUEST, false);
    }

    private function controllerEvent(callable $controller): ControllerEvent
    {
        $kernel = new HttpKernel(new EventDispatcher(), new ControllerResolver(), null, new ArgumentResolver());

        return new ControllerEvent($kernel, $controller, Request::create('/'), HttpKernelInterface::MAIN_REQUEST);
    }
}

/**
 * @internal
 */
final class LifecycleRecordingController implements RequestHandlingInterface
{
    public ?Request $request = null;

    public function setRequest(Request $request): void
    {
        $this->request = $request;
    }

    public function preHandle(): void {}

    public function handle(): void {}

    public function action(): Response
    {
        return new Response('ok');
    }
}
