<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Controller;

use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Tests\Http\Fixture\HelperActionsController;
use Middag\Framework\Tests\Http\Support\Host\HostKernel;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The Symfony-named controller helpers, seen through the kernel.
 *
 * @internal
 */
#[CoversClass(AbstractController::class)]
final class ControllerHelpersKernelTest extends TestCase
{
    #[Test]
    public function createNotFoundExceptionIsAnsweredWithA404(): void
    {
        $response = $this->handle((new ServerRequest('GET', '/missing'))->withHeader('Accept', 'application/json'));

        $this->assertSame(404, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($body);
        $this->assertSame('Task 7 not found', $body['message']);
        $this->assertSame('not_found', $body['error']);
    }

    #[Test]
    #[DataProvider('bodies')]
    public function aBodyThatIsNeitherAFormNorJsonIsA415(?string $type, string $body, int $status): void
    {
        $request = Request::create('/state', 'POST', server: $type === null ? [] : ['CONTENT_TYPE' => $type], content: $body);

        if ($type === null) {
            $request->headers->remove('Content-Type');
        }

        $this->assertSame($status, $this->kernel()->handleRequest($request)->getStatusCode());
    }

    /**
     * @return iterable<string, array{null|string, string, int}>
     */
    public static function bodies(): iterable
    {
        yield 'XML' => ['application/xml', '<order/>', 415];

        yield 'XML of an API' => ['application/atom+xml; charset=utf-8', '<order/>', 415];

        yield 'broken JSON' => ['application/json', '{"a":', 400];

        yield 'broken JSON of an API' => ['application/vnd.api+json', '{"a":', 400];

        yield 'JSON' => ['application/json', '{"a":1}', 200];

        yield 'JSON sent as a text, as a browser does' => ['text/plain;charset=UTF-8', '{"a":1}', 200];

        yield 'nothing said, and not JSON' => [null, '<order/>', 400];

        yield 'no body' => ['application/xml', '', 200];
    }

    #[Test]
    public function redirectToRouteDefaultsTo302AsInSymfony(): void
    {
        $response = $this->handle(new ServerRequest('GET', '/to-route'));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/tasks/5', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function redirectToRouteAfterAnInertiaPostKeepsItsStatus(): void
    {
        // Only PUT, PATCH and DELETE are upgraded to 303; a redirect after POST keeps its status.
        $response = $this->handle((new ServerRequest('POST', '/to-route'))->withHeader('X-Inertia', 'true'));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/tasks/5', $response->getHeaderLine('Location'));
    }

    #[Test]
    #[DataProvider('writeMethods')]
    public function redirectToRouteAfterAWriteWithoutInertiaKeeps302AsInSymfony(string $method): void
    {
        $response = $this->handle(new ServerRequest($method, '/to-route'));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/tasks/5', $response->getHeaderLine('Location'));
    }

    #[Test]
    #[DataProvider('writeMethods')]
    public function redirectToRouteKeepsAnExplicit303AfterAWriteWithoutInertia(string $method): void
    {
        $response = $this->handle(new ServerRequest($method, '/to-route-see-other'));

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/tasks/5', $response->getHeaderLine('Location'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writeMethods(): iterable
    {
        yield 'POST' => ['POST'];

        yield 'PUT' => ['PUT'];

        yield 'PATCH' => ['PATCH'];

        yield 'DELETE' => ['DELETE'];
    }

    #[Test]
    public function redirectToRouteAfterAnInertiaPutIsUpgradedTo303(): void
    {
        $response = $this->handle((new ServerRequest('PUT', '/to-route'))->withHeader('X-Inertia', 'true'));

        $this->assertSame(303, $response->getStatusCode());
    }

    #[Test]
    public function redirectToAnUnknownRouteThrowsRouteNotFoundException(): void
    {
        $this->expectException(RouteNotFoundException::class);

        $this->kernel()->handleRequest(Request::create('/to-unknown'), catch: false);
    }

    #[Test]
    public function generateUrlTakesTheSymfonyReferenceType(): void
    {
        $response = $this->handle(new ServerRequest('GET', 'http://example.test/url'));

        $this->assertSame(
            ['path' => '/tasks/5', 'absolute' => 'http://example.test/tasks/5'],
            json_decode((string) $response->getBody(), true),
        );
    }

    #[Test]
    public function theControllerReadsTheDispatchedRequest(): void
    {
        $request = (new ServerRequest('POST', '/state?page=2', ['Content-Type' => 'application/json', 'X-Inertia' => 'true']))
            ->withQueryParams(['page' => '2'])
            ->withBody((new Psr17Factory())->createStream('{"title":"Write docs"}'));

        $response = $this->handle($request);

        $this->assertSame(
            ['params' => ['page' => '2'], 'payload' => ['title' => 'Write docs'], 'inertia' => true],
            json_decode((string) $response->getBody(), true),
        );
    }

    private function handle(ServerRequest $request): ResponseInterface
    {
        return $this->kernel()->handle($request);
    }

    private function kernel(): HostKernel
    {
        $routes = new RouteCollection();
        $routes->add('tasks.show', new Route('/tasks/{id}', ['_controller' => [HelperActionsController::class, 'state']]));
        $routes->add('missing', new Route('/missing', ['_controller' => [HelperActionsController::class, 'missing']]));
        $routes->add('to_route', new Route('/to-route', ['_controller' => [HelperActionsController::class, 'toRoute']]));
        $routes->add('to_route_see_other', new Route('/to-route-see-other', ['_controller' => [HelperActionsController::class, 'toRouteSeeOther']]));
        $routes->add('to_unknown', new Route('/to-unknown', ['_controller' => [HelperActionsController::class, 'toUnknownRoute']]));
        $routes->add('url', new Route('/url', ['_controller' => [HelperActionsController::class, 'url']]));
        $routes->add('state', new Route('/state', ['_controller' => [HelperActionsController::class, 'state']]));

        return HostKernel::build(
            $routes,
            [HelperActionsController::class],
            configure: static function (ContainerBuilder $container): void {
                $container->register(UrlGeneratorInterface::class, UrlGenerator::class)
                    ->setArguments([new Reference(RouteCollection::class), new Reference(RequestContext::class)]);
            },
        );
    }
}
