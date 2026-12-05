<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Controller;

use LogicException;
use Middag\Framework\Http\Controller\AbstractController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * @internal
 */
#[CoversClass(AbstractController::class)]
final class AbstractControllerTest extends TestCase
{
    #[Test]
    public function setContainerLeavesTheRequestStateAlone(): void
    {
        $controller = new AbstractControllerTestController();
        $controller->setContainer($this->container());

        $this->assertNotInstanceOf(Request::class, $controller->exposeRequest());
        $this->assertSame([], $controller->exposeParams());
        $this->assertSame([], $controller->exposePayload());
    }

    #[Test]
    public function setContainerDoesNotRunTheRequestHook(): void
    {
        $controller = new AbstractControllerTestController();
        $controller->setContainer($this->container());
        $controller->setRequest(Request::create('/tasks', 'GET'));

        $this->assertSame([], $controller->exposePayload());
        $this->assertSame(1, $controller->initializations);
    }

    #[Test]
    public function initializeRequestIsAHookRunOncePerBoundRequest(): void
    {
        $controller = new AbstractControllerTestController();
        $controller->setRequest(Request::create('/a?x=1'));
        $controller->setRequest(Request::create('/b?y=2'));

        $this->assertSame(2, $controller->initializations);
        $this->assertSame(['y' => '2'], $controller->exposeParams());
    }

    #[Test]
    public function generateUrlAndRedirectToRouteThrowRouteNotFoundForAnUnknownName(): void
    {
        $controller = new AbstractControllerTestController();
        $controller->setContainer($this->container([UrlGeneratorInterface::class => $this->urlGenerator()]));

        try {
            $controller->exposeGenerateUrl('tasks.unknown');
            $this->fail('generateUrl() should throw.');
        } catch (RouteNotFoundException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(RouteNotFoundException::class);
        $controller->exposeRedirectToRoute('tasks.unknown');
    }

    #[Test]
    public function createNotFoundExceptionFollowsTheSymfonySignature(): void
    {
        $previous = new RuntimeException('db miss');
        $controller = new AbstractControllerTestController();

        $default = $controller->exposeCreateNotFoundException();
        $this->assertSame('Not Found', $default->getMessage());
        $this->assertSame(404, $default->getStatusCode());

        $custom = $controller->exposeCreateNotFoundException('Task 7 not found', $previous);
        $this->assertSame('Task 7 not found', $custom->getMessage());
        $this->assertSame($previous, $custom->getPrevious());
    }

    #[Test]
    public function isInertiaRequestReadsTheXInertiaHeader(): void
    {
        $controller = new AbstractControllerTestController();
        $this->assertFalse($controller->exposeIsInertiaRequest());

        $controller->setRequest(Request::create('/tasks'));
        $this->assertFalse($controller->exposeIsInertiaRequest());

        $controller->setRequest(Request::create('/tasks', server: ['HTTP_X_INERTIA' => 'true']));
        $this->assertTrue($controller->exposeIsInertiaRequest());
    }

    #[Test]
    public function setRequestPopulatesParamsAndPayload(): void
    {
        $controller = new AbstractControllerTestController();
        $controller->setRequest(Request::create('/tasks?foo=bar&page=2', 'POST', ['field' => 'value']));

        $this->assertSame(['foo' => 'bar', 'page' => '2'], $controller->exposeParams());
        $this->assertSame(['field' => 'value'], $controller->exposePayload());
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function lifecycleHooksAreInertNoOps(): void
    {
        $controller = new AbstractControllerTestController();

        $controller->handle();
    }

    #[Test]
    public function isJsonIsFalseWithoutARequest(): void
    {
        $this->assertFalse((new AbstractControllerTestController())->exposeIsJson());
    }

    #[Test]
    public function isJsonDetectsXmlHttpRequests(): void
    {
        $controller = new AbstractControllerTestController();
        $controller->setRequest(Request::create('/', 'GET', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']));

        $this->assertTrue($controller->exposeIsJson());
    }

    #[Test]
    public function isJsonHonoursTheAcceptHeader(): void
    {
        $json = new AbstractControllerTestController();
        $json->setRequest(Request::create('/', 'GET', server: ['HTTP_ACCEPT' => 'application/json']));
        $this->assertTrue($json->exposeIsJson());

        $html = new AbstractControllerTestController();
        $html->setRequest(Request::create('/', 'GET', server: ['HTTP_ACCEPT' => 'text/html']));
        $this->assertFalse($html->exposeIsJson());
    }

    #[Test]
    public function responseReturnsJsonForArrayData(): void
    {
        $controller = new AbstractControllerTestController();
        $controller->setRequest(Request::create('/'));

        $response = $controller->exposeResponse(['ok' => true], Response::HTTP_ACCEPTED);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(202, $response->getStatusCode());
    }

    #[Test]
    public function responseReturnsJsonWhenTheClientWantsJson(): void
    {
        $controller = new AbstractControllerTestController();
        $controller->setRequest(Request::create('/', 'GET', server: ['HTTP_ACCEPT' => 'application/json']));

        $this->assertInstanceOf(JsonResponse::class, $controller->exposeResponse('plain text'));
    }

    #[Test]
    public function responseReturnsPlainResponseForScalarHtmlRequests(): void
    {
        $controller = new AbstractControllerTestController();
        $controller->setRequest(Request::create('/', 'GET', server: ['HTTP_ACCEPT' => 'text/html']));

        $response = $controller->exposeResponse('hello', Response::HTTP_CREATED);

        $this->assertNotInstanceOf(JsonResponse::class, $response);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('hello', $response->getContent());
    }

    #[Test]
    public function jsonResponseWrapsDataVerbatim(): void
    {
        $controller = new AbstractControllerTestController();

        $response = $controller->exposeJsonResponse(['id' => 7], Response::HTTP_CREATED);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('{"id":7}', $response->getContent());
    }

    #[Test]
    public function redirectDefaultsToFound(): void
    {
        $response = (new AbstractControllerTestController())->exposeRedirect('/home');

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/home', $response->getTargetUrl());
    }

    #[Test]
    public function redirectToRouteResolvesNamedRoutes(): void
    {
        $controller = new AbstractControllerTestController();
        $controller->setContainer($this->container([UrlGeneratorInterface::class => $this->urlGenerator()]));

        $response = $controller->exposeRedirectToRoute('tasks.show', ['id' => 5]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/tasks/5', $response->getTargetUrl());
    }

    #[Test]
    public function redirectToRouteThrowsWithoutAGenerator(): void
    {
        $controller = new AbstractControllerTestController();
        $controller->setContainer($this->container());

        $this->expectException(LogicException::class);
        $controller->exposeRedirectToRoute('tasks.show', ['id' => 5]);
    }

    #[Test]
    public function redirectBackPrefersTheRefererThenFallsBackToRoot(): void
    {
        $withReferer = new AbstractControllerTestController();
        $withReferer->setRequest(Request::create('/tasks', 'POST', server: ['HTTP_REFERER' => 'http://localhost/tasks/create']));
        $this->assertSame('/tasks/create', $withReferer->exposeRedirectBack()->getTargetUrl());

        // No request at all → the referer branch is skipped and "/" is used.
        $this->assertSame('/', (new AbstractControllerTestController())->exposeRedirectBack()->getTargetUrl());
    }

    #[Test]
    public function flashWritesToTheFlashBagOfTheRequestsSession(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $controller = new AbstractControllerTestController();
        $controller->setContainer($this->container([RequestStack::class => $this->stackWithSession($session)]));
        $controller->exposeFlash('success', 'Saved.');
        $controller->exposeFlash('success', 'Again.');

        $this->assertSame(['success' => ['Saved.', 'Again.']], $session->getFlashBag()->all());
    }

    #[Test]
    public function flashWithoutASessionThrowsALogicException(): void
    {
        $stack = new RequestStack();
        $stack->push(new Request());

        $noSession = new AbstractControllerTestController();
        $noSession->setContainer($this->container([RequestStack::class => $stack]));

        $this->expectException(LogicException::class);
        $noSession->exposeFlash('success', 'Saved.');
    }

    #[Test]
    public function flashWithoutARequestStackThrowsALogicException(): void
    {
        $noStack = new AbstractControllerTestController();
        $noStack->setContainer($this->container());

        $this->expectException(LogicException::class);
        $noStack->exposeFlash('success', 'Saved.');
    }

    #[Test]
    public function flashWithASessionThatHasNoFlashBagThrowsALogicException(): void
    {
        $request = new Request();
        $request->setSession(self::createStub(SessionInterface::class));

        $stack = new RequestStack();
        $stack->push($request);

        $noFlashBag = new AbstractControllerTestController();
        $noFlashBag->setContainer($this->container([RequestStack::class => $stack]));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('has no flash bag');
        $noFlashBag->exposeFlash('success', 'Saved.');
    }

    private function stackWithSession(Session $session): RequestStack
    {
        $request = new Request();
        $request->setSession($session);

        $stack = new RequestStack();
        $stack->push($request);

        return $stack;
    }

    private function urlGenerator(): UrlGeneratorInterface
    {
        $routes = new RouteCollection();
        $routes->add('tasks.show', new Route('/tasks/{id}'));

        return new UrlGenerator($routes, new RequestContext());
    }

    /**
     * @param array<string, object> $services
     */
    private function container(array $services = []): ContainerInterface
    {
        return new readonly class($services) implements ContainerInterface {
            /**
             * @param array<string, object> $services
             */
            public function __construct(private array $services) {}

            public function get(string $id): object
            {
                if (!isset($this->services[$id])) {
                    throw new RuntimeException('Unbound service: ' . $id);
                }

                return $this->services[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]);
            }
        };
    }
}

/**
 * @internal
 */
final class AbstractControllerTestController extends AbstractController
{
    public int $initializations = 0;

    /**
     * @param array<string, mixed> $parameters
     */
    public function exposeGenerateUrl(string $route, array $parameters = []): string
    {
        return $this->generateUrl($route, $parameters);
    }

    public function exposeCreateNotFoundException(string $message = 'Not Found', ?Throwable $previous = null): NotFoundHttpException
    {
        return !$previous instanceof Throwable && $message === 'Not Found'
            ? $this->createNotFoundException()
            : $this->createNotFoundException($message, $previous);
    }

    public function exposeIsInertiaRequest(): bool
    {
        return $this->isInertiaRequest();
    }

    public function exposeRequest(): ?Request
    {
        return $this->request;
    }

    /**
     * @return array<string, mixed>
     */
    public function exposeParams(): array
    {
        return $this->params;
    }

    /**
     * @return array<string, mixed>
     */
    public function exposePayload(): array
    {
        return $this->payload;
    }

    public function exposeIsJson(): bool
    {
        return $this->isJson();
    }

    public function exposeResponse(mixed $data, int $status = Response::HTTP_OK): JsonResponse|Response
    {
        return $this->response($data, $status);
    }

    public function exposeJsonResponse(mixed $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return $this->jsonResponse($data, $status);
    }

    public function exposeRedirect(string $url, int $status = Response::HTTP_FOUND): RedirectResponse
    {
        return $this->redirect($url, $status);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function exposeRedirectToRoute(string $route, array $params = []): RedirectResponse
    {
        return $this->redirectToRoute($route, $params);
    }

    public function exposeRedirectBack(): RedirectResponse
    {
        return $this->redirectBack();
    }

    public function exposeFlash(string $key, mixed $value): void
    {
        $this->flash($key, $value);
    }

    protected function initializeRequest(): void
    {
        ++$this->initializations;
        parent::initializeRequest();
    }
}
