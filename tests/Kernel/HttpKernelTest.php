<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Psr15\Psr15RequestHandler;
use Middag\Framework\Http\Session\ArraySession;
use Middag\Framework\Tests\Http\Fixture\AuthPolicyController;
use Middag\Framework\Tests\Http\Fixture\BogusMiddlewareController;
use Middag\Framework\Tests\Http\Fixture\GatedController;
use Middag\Framework\Tests\Http\Fixture\InnerMiddleware;
use Middag\Framework\Tests\Http\Fixture\MiddlewareController;
use Middag\Framework\Tests\Http\Fixture\OuterMiddleware;
use Middag\Framework\Tests\Http\Fixture\PlainActionController;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Middag\Framework\Tests\Http\Support\StubCapabilityChecker;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * @internal
 */
#[CoversClass(HttpKernelFactory::class)]
#[CoversClass(Psr15RequestHandler::class)]
final class HttpKernelTest extends TestCase
{
    #[Test]
    public function implementsPsr15RequestHandler(): void
    {
        // The PSR-15 edge is its own class around Symfony's kernel (FW-001,
        // PSR-15 edge): the kernel itself is a Symfony HttpKernelInterface.
        $kernel = $this->kernel(new RouteCollection());

        $this->assertInstanceOf(HttpKernelInterface::class, $kernel->kernel());
        $this->assertInstanceOf(RequestHandlerInterface::class, new Psr15RequestHandler($kernel->kernel()));
    }

    #[Test]
    public function returnsPsrResponseForMatchedRoute(): void
    {
        $routes = new RouteCollection();
        $routes->add('hello', new Route(
            '/hello',
            ['_controller' => fn (): JsonResponse => new JsonResponse(['msg' => 'world'])],
        ));

        $kernel = $this->kernel($routes);
        $request = new ServerRequest('GET', '/hello');

        $response = $kernel->handle($request);

        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('{"msg":"world"}', (string) $response->getBody());
    }

    #[Test]
    public function returns404ForUnknownRoute(): void
    {
        $kernel = $this->kernel(new RouteCollection());
        $request = (new ServerRequest('GET', '/nope'))
            ->withHeader('Accept', 'application/json');

        $response = $kernel->handle($request);

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertStringContainsString('not_found', (string) $response->getBody());
    }

    #[Test]
    public function optionsIsNotAnsweredGloballyWithAWildcard(): void
    {
        $kernel = $this->kernel(new RouteCollection());
        $request = (new ServerRequest('OPTIONS', '/anything'))
            ->withHeader('Origin', 'https://app.example')
            ->withHeader('Access-Control-Request-Method', 'POST');

        $response = $kernel->handle($request);

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
    }

    /**
     * A method-restricted write route matches out of the box, without the
     * host pre-seeding the RequestContext. Previously this 405'd.
     */
    #[Test]
    public function matchesMethodRestrictedRouteWithoutContextSeeding(): void
    {
        $routes = new RouteCollection();
        $routes->add('create', (new Route(
            '/tasks',
            ['_controller' => fn (): JsonResponse => new JsonResponse(['ok' => true], 201)],
        ))->setMethods(['POST']));

        $kernel = $this->kernel($routes);
        $response = $kernel->handle(new ServerRequest('POST', '/tasks'));

        $this->assertSame(201, $response->getStatusCode());
        $this->assertStringContainsString('"ok":true', (string) $response->getBody());
    }

    /**
     * A thrown MiddagValidationException reaches the client as 422 with its
     * field-level error map intact (previously dropped by the generic catch).
     */
    #[Test]
    public function validationExceptionSurfacesErrorMapAs422(): void
    {
        $routes = new RouteCollection();
        $routes->add('store', new Route('/store', ['_controller' => static function (): never {
            throw new MiddagValidationException('Validation failed', ['title' => 'Title is required']);
        }]));

        $kernel = $this->kernel($routes);
        $request = (new ServerRequest('GET', '/store'))->withHeader('Accept', 'application/json');
        $response = $kernel->handle($request);

        $this->assertSame(422, $response->getStatusCode());

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame('validation_failed', $body['error']);
        $this->assertSame(['title' => 'Title is required'], $body['errors']);
    }

    /**
     * A typed exception thrown inside a bus handler (wrapped by Symfony
     * Messenger in HandlerFailedException) is unwrapped and mapped to its declared
     * status (404), not a generic 500.
     */
    #[Test]
    public function unwrapsHandlerFailedExceptionToTypedStatus(): void
    {
        $routes = new RouteCollection();
        $routes->add('destroy', new Route('/destroy', ['_controller' => static function (): never {
            throw new HandlerFailedException(
                new Envelope(new stdClass()),
                [new MiddagNotFoundException('Task not found')],
            );
        }]));

        $kernel = $this->kernel($routes);
        $request = (new ServerRequest('GET', '/destroy'))->withHeader('Accept', 'application/json');
        $response = $kernel->handle($request);

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertStringContainsString('"error":"not_found"', (string) $response->getBody());
    }

    #[Test]
    public function delegatesErrorRenderingToInjectedRenderer(): void
    {
        $renderer = new class implements ExceptionRendererInterface {
            public function render(
                Throwable $throwable,
                Request $request,
                int $statusCode,
                string $errorCode,
                string $message,
                bool $isJson,
            ): Response {
                return new Response('custom:' . $errorCode . ':' . $statusCode, $statusCode);
            }
        };

        $kernel = $this->kernel(new RouteCollection(), instances: [ExceptionRendererInterface::class => $renderer]);

        $response = $kernel->handle(new ServerRequest('GET', '/nope'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('custom:not_found:404', (string) $response->getBody());
    }

    #[Test]
    public function injectsBasePathIntoContextSoGeneratedUrlsHonourTheEntryPoint(): void
    {
        $routes = new RouteCollection();
        $routes->add('home', new Route('/home', ['_controller' => static fn (): JsonResponse => new JsonResponse([])]));

        // The entry point is the script the request was made to (SCRIPT_NAME),
        // not a kernel option.
        $kernel = $this->kernel($routes);
        $kernel->handle(new ServerRequest(
            'GET',
            'http://example.test/local/middag/index.php/home',
            serverParams: ['SCRIPT_NAME' => '/local/middag/index.php', 'SCRIPT_FILENAME' => '/srv/local/middag/index.php'],
        ));

        self::assertSame('/local/middag/index.php', $kernel->context->getBaseUrl());
        self::assertSame(
            '/local/middag/index.php/home',
            (new UrlGenerator($routes, $kernel->context))->generate('home'),
        );
    }

    #[Test]
    public function nonResponseReturnIsWrappedInJson(): void
    {
        $routes = new RouteCollection();
        $routes->add('data', new Route('/data', ['_controller' => static fn (): array => ['ok' => 1]]));

        $response = $this->kernel($routes)->handle(new ServerRequest('GET', '/data'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"ok":1}', (string) $response->getBody());
    }

    #[Test]
    public function methodNotAllowedMapsTo405(): void
    {
        $routes = new RouteCollection();
        $routes->add('create', (new Route('/tasks', ['_controller' => static fn (): JsonResponse => new JsonResponse([])]))->setMethods(['POST']));

        $request = (new ServerRequest('GET', '/tasks'))->withHeader('Accept', 'application/json');
        $response = $this->kernel($routes)->handle($request);

        self::assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $response->getStatusCode());
        self::assertStringContainsString('method_not_allowed', (string) $response->getBody());
    }

    #[Test]
    public function genericExceptionMapsToServerError500(): void
    {
        $routes = new RouteCollection();
        $routes->add('boom', new Route('/boom', ['_controller' => static function (): never {
            throw new RuntimeException('kaboom');
        }]));

        $request = (new ServerRequest('GET', '/boom'))->withHeader('Accept', 'application/json');
        $response = $this->kernel($routes)->handle($request);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertStringContainsString('server_error', (string) $response->getBody());
    }

    #[Test]
    public function uncallableControllerYieldsServerError(): void
    {
        $routes = new RouteCollection();
        $routes->add('bad', new Route('/bad', ['_controller' => 'DefinitelyNotACallableClassName']));

        $request = (new ServerRequest('GET', '/bad'))->withHeader('Accept', 'application/json');
        $response = $this->kernel($routes)->handle($request);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    }

    #[Test]
    public function xhrRequestNegotiatesJsonError(): void
    {
        // No Accept header, but X-Requested-With marks it as an XHR → JSON body.
        $request = (new ServerRequest('GET', '/nope'))->withHeader('X-Requested-With', 'XMLHttpRequest');
        $response = $this->kernel(new RouteCollection())->handle($request);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertStringContainsString('not_found', (string) $response->getBody());
    }

    #[Test]
    public function stringControllerFqcnMethodIsResolvedFromContainer(): void
    {
        $routes = new RouteCollection();
        $routes->add('str', new Route('/str', ['_controller' => PlainActionController::class . '::show']));

        $response = $this->kernel($routes, [PlainActionController::class])->handle(new ServerRequest('GET', '/str'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"via":"string-controller"}', (string) $response->getBody());
    }

    #[Test]
    public function containerBoundExceptionRendererIsPreferred(): void
    {
        $renderer = new class implements ExceptionRendererInterface {
            public function render(
                Throwable $throwable,
                Request $request,
                int $statusCode,
                string $errorCode,
                string $message,
                bool $isJson,
            ): Response {
                return new Response('bound:' . $errorCode, $statusCode);
            }
        };

        $response = $this->kernel(new RouteCollection(), instances: [ExceptionRendererInterface::class => $renderer])->handle(new ServerRequest('GET', '/nope'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('bound:not_found', (string) $response->getBody());
    }

    #[Test]
    public function classLevelAuthAppliesToActionsWithoutTheirOwn(): void
    {
        $routes = new RouteCollection();
        $routes->add('guarded', new Route('/guarded', ['_controller' => [AuthPolicyController::class, 'guarded']]));

        $response = $this->kernel($routes, [AuthPolicyController::class], instances: [AuthenticatorInterface::class => $this->loggedIn(), CapabilityCheckerInterface::class => new StubCapabilityChecker()])->handle(new ServerRequest('GET', '/guarded'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('guarded', (string) $response->getBody());
    }

    #[Test]
    public function aPublicRouteIsNotCheckedForLoginOrCapability(): void
    {
        $routes = new RouteCollection();
        $routes->add('open', new Route('/open', ['_controller' => [AuthPolicyController::class, 'open']]));

        // A logged-out caller, no capability checker: the class-level #[Auth]
        // would refuse both, the opt-out on the action wins. The missing checker
        // is the point of the test, so the boot check, which refuses it, is off.
        $response = $this->kernel($routes, [AuthPolicyController::class], instances: [AuthenticatorInterface::class => new SessionAuthenticator(new ArraySession())], accessBootCheck: false)
            ->handle(new ServerRequest('GET', '/open'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('open', (string) $response->getBody());
    }

    #[Test]
    public function actionWithNoAuthAttributeAnywhereStaysUngated(): void
    {
        $routes = new RouteCollection();
        $routes->add('plain-auth', new Route('/plain-auth', ['_controller' => [GatedController::class, 'plain']]));

        // No authenticator is bound while the fixture declares #[Auth] on another
        // action: the runtime answer is the subject, so the boot check is off.
        $response = $this->kernel($routes, [GatedController::class], accessBootCheck: false)->handle(new ServerRequest('GET', '/plain-auth'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('plain', (string) $response->getBody());
    }

    #[Test]
    public function middlewareRegisteredInContainerIsResolvedFromItInsteadOfBeingInstantiated(): void
    {
        $routes = new RouteCollection();
        $routes->add('mw', new Route('/mw', ['_controller' => [MiddlewareController::class, 'run']]));

        // Both middleware are services: the class-level one and the method-level
        // one are built by the container, never by a zero-argument `new`.
        $response = $this->kernel($routes, [MiddlewareController::class], services: [OuterMiddleware::class, InnerMiddleware::class])->handle(new ServerRequest('GET', '/mw'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('inner outer', $response->getHeaderLine('X-Chain'));
    }

    #[Test]
    public function middlewareNotImplementingTheContractIsRejected(): void
    {
        $routes = new RouteCollection();
        $routes->add('bogus', new Route('/bogus', ['_controller' => [BogusMiddlewareController::class, 'run']]));

        $request = (new ServerRequest('GET', '/bogus'))->withHeader('Accept', 'application/json');
        $response = $this->kernel($routes, [BogusMiddlewareController::class])->handle($request);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    }

    #[Test]
    public function inertiaSafeMethodResponseIsLeftUnchanged(): void
    {
        $routes = new RouteCollection();
        $routes->add('page', new Route('/page', ['_controller' => static fn (): JsonResponse => new JsonResponse(['ok' => 1])]));

        // An Inertia GET (safe method) skips the 303 upgrade and returns as-is.
        $request = (new ServerRequest('GET', '/page'))->withHeader('X-Inertia', 'true');
        $response = $this->kernel($routes)->handle($request);

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function emptyWrappedExceptionUnwrapsToItselfAsServerError(): void
    {
        $wrapper = new class('nothing wrapped') extends RuntimeException implements WrappedExceptionsInterface {
            public function getWrappedExceptions(?string $class = null, bool $recursive = false): array
            {
                return [];
            }
        };

        $routes = new RouteCollection();
        $routes->add('wrap', new Route('/wrap', ['_controller' => static function () use ($wrapper): never {
            throw $wrapper;
        }]));

        $request = (new ServerRequest('GET', '/wrap'))->withHeader('Accept', 'application/json');
        $response = $this->kernel($routes)->handle($request);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertStringContainsString('server_error', (string) $response->getBody());
    }

    /**
     * @param list<class-string>    $controllers controller services
     * @param list<class-string>    $services    route middleware services
     * @param array<string, object> $instances   prebuilt services (authenticator, renderer)
     */
    private function kernel(RouteCollection $routes, array $controllers = [], array $services = [], array $instances = [], bool $accessBootCheck = true): ContainerKernel
    {
        return ContainerKernel::build($routes, $controllers, services: $services, instances: $instances, accessBootCheck: $accessBootCheck);
    }

    private function loggedIn(): SessionAuthenticator
    {
        $authenticator = new SessionAuthenticator(new ArraySession());
        $authenticator->login(42);

        return $authenticator;
    }
}
