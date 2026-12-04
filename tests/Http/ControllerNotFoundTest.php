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

use Middag\Framework\Http\Controller\LocatorControllerResolver;
use Middag\Framework\Http\EventListener\ExceptionRenderListener;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Route;

/**
 * Symfony's `ControllerResolver` answers `false` for a route that carries no
 * `_controller`; the kernel turns that into a 404 with the framework envelope.
 * A `_controller` that names a class or method that does not exist is a
 * different failure, an `InvalidArgumentException` from the resolver, and stays
 * a 500: the resolver never turns "not callable" into a 404.
 *
 * @internal
 */
#[CoversClass(LocatorControllerResolver::class)]
#[CoversClass(ExceptionRenderListener::class)]
final class ControllerNotFoundTest extends TestCase
{
    #[Test]
    public function aRouteWithoutAControllerIsANotFoundEnvelope(): void
    {
        $response = $this->send(new Route('/nowhere'));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));

        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertFalse($body['success'] ?? null);
        self::assertSame('not_found', $body['error'] ?? null);
        // Symfony's own text ("Unable to find the controller for path ...")
        // describes framework internals: the client gets the status text, and
        // the text stays in the log.
        self::assertSame('Not Found', $body['message'] ?? null);
    }

    #[Test]
    public function aMissingControllerMethodStaysAServerError(): void
    {
        $response = $this->send(new Route('/nowhere', ['_controller' => [self::class, 'noSuchAction']]));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    }

    #[Test]
    public function aMissingControllerClassStaysAServerError(): void
    {
        $response = $this->send(new Route('/nowhere', ['_controller' => 'Not\A\Class::action']));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    }

    #[Test]
    public function anHttpExceptionThrownOnPurposeByAnActionKeepsItsMessage(): void
    {
        $response = $this->send(new Route('/nowhere', ['_controller' => static function (): never {
            throw HttpException::fromStatusCode(409, 'Order already paid');
        }]));

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame('Order already paid', $this->body($response)['message'] ?? null);
    }

    #[Test]
    public function theNotFoundOfAMissingQueryParameterKeepsItsMessage(): void
    {
        $response = $this->send(new Route('/nowhere', ['_controller' => static fn (#[MapQueryParameter] int $page): array => ['page' => $page]]));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame('Missing query parameter "page".', $this->body($response)['message'] ?? null);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function body(ResponseInterface $response): array
    {
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    private function send(Route $route, bool $debug = false): ResponseInterface
    {
        return KernelHarness::create()
            ->debug($debug)
            ->withRoute('nowhere', $route)
            ->handle((new ServerRequest('GET', '/nowhere'))->withHeader('Accept', 'application/json'));
    }
}
