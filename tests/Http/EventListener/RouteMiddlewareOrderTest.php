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

use ArrayObject;
use Closure;
use LogicException;
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Contract\RouteMiddlewareInterface;
use Middag\Framework\Http\EventListener\RefuseController;
use Middag\Framework\Http\EventListener\RouteMiddlewareListener;
use Middag\Framework\Http\Middleware\AbstractRouteMiddleware;
use Middag\Framework\Tests\Http\EventListener\Support\KernelBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Order of the route middleware against argument resolution: first phase on
 * `kernel.controller` before anything about the action's arguments runs,
 * second phase on `kernel.response`.
 *
 * The test is instrumented. A value resolver, a `kernel.controller_arguments`
 * listener (where `#[MapRequestPayload]` deserializes) and the factory of a
 * service the action asks for each count their calls. With a refusing
 * middleware none of them runs and the action never runs. `after()` also runs
 * on an error response, and not on the middleware that refused.
 *
 * @internal
 */
#[CoversClass(RouteMiddlewareListener::class)]
#[CoversClass(RefuseController::class)]
final class RouteMiddlewareOrderTest extends TestCase
{
    /** @var ArrayObject<int, string> */
    private ArrayObject $log;

    protected function setUp(): void
    {
        $this->log = new ArrayObject();
    }

    #[Test]
    public function aRefusingMiddlewareRunsNoResolverNoServiceConstructionNoDeserialization(): void
    {
        $refusing = $this->middleware('refuse', refuse: new Response('no', 403));
        $second = $this->middleware('second');

        $response = $this->dispatch(['refuse' => $refusing, 'second' => $second]);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('no', $response->getContent());
        self::assertSame(['construct:refuse', 'before:refuse'], $this->log->getArrayCopy(), 'the second middleware, the resolver, the arguments event and the action never ran');
    }

    #[Test]
    public function afterRunsInnermostFirstAndAlsoOnTheRefusalResponseForTheOuterOnes(): void
    {
        $outer = $this->middleware('outer');
        $inner = $this->middleware('inner');
        $refusing = $this->middleware('refuse', refuse: new Response('no', 401));

        $this->dispatch(['outer' => $outer, 'inner' => $inner, 'refuse' => $refusing]);

        self::assertSame(['construct:outer', 'before:outer', 'construct:inner', 'before:inner', 'construct:refuse', 'before:refuse', 'after:inner', 'after:outer'], $this->log->getArrayCopy());
    }

    #[Test]
    public function withNoRefusalTheOrderIsBeforeResolverArgumentsActionAfter(): void
    {
        $one = $this->middleware('one');

        $response = $this->dispatch(['one' => $one]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['construct:one', 'before:one', 'resolver', 'arguments', 'action', 'after:one'], $this->log->getArrayCopy());
    }

    #[Test]
    public function afterAlsoRunsOnAnErrorResponse(): void
    {
        $one = $this->middleware('one');

        $response = $this->dispatch(['one' => $one], static function (): never {
            throw new NotFoundHttpException('gone');
        });

        self::assertSame(404, $response->getStatusCode());
        self::assertContains('after:one', $this->log->getArrayCopy());
    }

    #[Test]
    public function anAfterThatThrowsLeavesTheOuterOnesTheirAfterOnTheErrorResponse(): void
    {
        $outer = $this->middleware('outer');
        $log = $this->log;
        $throwing = new class($log) extends AbstractRouteMiddleware {
            /**
             * @param ArrayObject<int, string> $log
             */
            public function __construct(private readonly ArrayObject $log) {}

            public function after(Request $request, Response $response): Response
            {
                $this->log->append('after:throwing');

                throw new RuntimeException('after failed');
            }
        };
        $inner = $this->middleware('inner');

        $response = $this->dispatch(['outer' => $outer, 'throwing' => $throwing, 'inner' => $inner]);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(
            ['after:inner', 'after:throwing', 'after:outer'],
            array_values(array_filter($this->log->getArrayCopy(), static fn (string $entry): bool => str_starts_with($entry, 'after:'))),
            'each after() runs once; the outer one runs on the error response',
        );
    }

    #[Test]
    public function afterMayReplaceTheResponse(): void
    {
        $replacing = new class extends AbstractRouteMiddleware {
            public function after(Request $request, Response $response): Response
            {
                return new Response('replaced', 202);
            }
        };

        $response = $this->dispatch(['m' => $replacing]);

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('replaced', $response->getContent());
    }

    #[Test]
    public function beforeReceivesTheRequestTheArgumentsAreResolvedFrom(): void
    {
        $mutating = new class extends AbstractRouteMiddleware {
            public function before(Request $request): ?Response
            {
                $request->attributes->set('mutated', 'by-middleware');

                return null;
            }
        };

        $seen = null;
        $this->dispatch(['m' => $mutating], static function (Request $request) use (&$seen): Response {
            $seen = $request->attributes->get('mutated');

            return new Response('ok');
        });

        self::assertSame('by-middleware', $seen);
    }

    #[Test]
    public function theInstancesThatRanAreStoredInTheRequestAttribute(): void
    {
        $one = $this->middleware('one');
        // `after` consumes the attribute; run only the first phase to read it.
        $kernelRequest = Request::create('/x');
        $listener = new RouteMiddlewareListener(new ServiceLocator(['one' => static fn (): object => $one]));
        $kernelRequest->attributes->set('_middleware', ['one']);
        $listener->before($this->controllerEvent($kernelRequest));

        self::assertSame([$one], $kernelRequest->attributes->get(RouteMiddlewareListener::ATTRIBUTE));
    }

    #[Test]
    public function aMiddlewareDeclaredByAttributeIsResolvedFromTheLocatorOutermostFirst(): void
    {
        $classLevel = $this->middleware('class');
        $methodLevel = $this->middleware('method');

        $controller = new #[Middleware(stdClass::class)] class {
            #[Middleware(ArrayObject::class)]
            public function action(): Response
            {
                return new Response('ok');
            }
        };

        $locator = new ServiceLocator([
            stdClass::class => static fn (): object => $classLevel,
            ArrayObject::class => static fn (): object => $methodLevel,
        ]);

        // A closure carries no attributes: the array callable is the `_controller`.
        $builder = (new KernelBuilder())->route('x', '/x', 'placeholder');
        $builder->routes->get('x')?->setDefault('_controller', [$controller, 'action']);
        $builder->dispatcher->addListener(KernelEvents::CONTROLLER, [new RouteMiddlewareListener($locator), 'before'], 64);
        $builder->dispatcher->addListener(KernelEvents::RESPONSE, [new RouteMiddlewareListener($locator), 'after'], 64);

        $builder->build()->handle(Request::create('/x'), HttpKernelInterface::MAIN_REQUEST, false);

        self::assertSame(['before:class', 'before:method', 'after:method', 'after:class'], $this->log->getArrayCopy());
    }

    #[Test]
    public function aMiddlewareMissingFromTheLocatorFailsLoudly(): void
    {
        $listener = new RouteMiddlewareListener(new ServiceLocator([]));
        $request = Request::create('/x');
        $request->attributes->set('_middleware', ['Missing\Middleware']);
        $request->attributes->set('_route', 'the_route');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Route middleware "Missing\Middleware" declared on route "the_route"');

        $listener->before($this->controllerEvent($request));
    }

    #[Test]
    public function aServiceThatIsNotATwoPhaseMiddlewareFailsLoudly(): void
    {
        $listener = new RouteMiddlewareListener(new ServiceLocator(['bad' => static fn (): object => new stdClass()]));
        $request = Request::create('/x');
        $request->attributes->set('_middleware', ['bad']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(RouteMiddlewareInterface::class);

        $listener->before($this->controllerEvent($request));
    }

    /**
     * @param array<string, RouteMiddlewareInterface> $services the locator content; the keys are the `_middleware` route default, in order
     */
    private function dispatch(array $services, ?Closure $action = null): Response
    {
        $ids = array_keys($services);
        $factories = [];

        foreach ($services as $id => $service) {
            $factories[$id] = function () use ($id, $service): RouteMiddlewareInterface {
                $this->log->append('construct:' . $id);

                return $service;
            };
        }

        $action ??= function (Request $request): Response {
            $this->log->append('action');

            return new Response('ok');
        };

        $builder = (new KernelBuilder())
            ->route('x', '/x', $action, defaults: ['_middleware' => $ids])
            ->withErrorPipeline()
            ->withArgumentResolver(new ArgumentResolver(null, [$this->instrumentedResolver()]));

        $listener = new RouteMiddlewareListener(new ServiceLocator($factories));
        $builder->dispatcher->addListener(KernelEvents::CONTROLLER, [$listener, 'before'], 64);
        $builder->dispatcher->addListener(KernelEvents::RESPONSE, [$listener, 'after'], 64);
        $builder->dispatcher->addListener(KernelEvents::CONTROLLER_ARGUMENTS, function (ControllerArgumentsEvent $event): void {
            // The refusal closure has no arguments; the action asks for the request.
            if ([] !== $event->getArguments()) {
                $this->log->append('arguments');
            }
        }, 0);

        return $builder->build()->handle(Request::create('/x'), HttpKernelInterface::MAIN_REQUEST, true);
    }

    private function middleware(string $name, ?Response $refuse = null): RouteMiddlewareInterface
    {
        return new class($name, $refuse, $this->log) extends AbstractRouteMiddleware {
            /**
             * @param ArrayObject<int, string> $log
             */
            public function __construct(private readonly string $name, private readonly ?Response $refuse, private readonly ArrayObject $log) {}

            public function before(Request $request): ?Response
            {
                $this->log->append('before:' . $this->name);

                return $this->refuse;
            }

            public function after(Request $request, Response $response): Response
            {
                $this->log->append('after:' . $this->name);

                return $response;
            }
        };
    }

    private function instrumentedResolver(): ValueResolverInterface
    {
        return new readonly class($this->log) implements ValueResolverInterface {
            /**
             * @param ArrayObject<int, string> $log
             */
            public function __construct(private ArrayObject $log) {}

            public function resolve(Request $request, ArgumentMetadata $argument): iterable
            {
                if (Request::class === $argument->getType()) {
                    $this->log->append('resolver');

                    return [$request];
                }

                return [];
            }
        };
    }

    private function controllerEvent(Request $request): ControllerEvent
    {
        $kernel = (new KernelBuilder())->build();

        return new ControllerEvent($kernel, static fn (): Response => new Response(), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
