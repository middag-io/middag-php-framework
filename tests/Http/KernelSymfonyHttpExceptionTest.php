<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use Middag\Framework\Http\HttpKernel;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * Any Symfony HttpExceptionInterface thrown by a controller maps to its own
 * status code and carries its headers onto the response.
 *
 * @internal
 */
#[CoversClass(HttpKernel::class)]
final class KernelSymfonyHttpExceptionTest extends TestCase
{
    /**
     * @param array<string, string> $headers
     */
    #[Test]
    #[DataProvider('provideHttpExceptions')]
    public function httpExceptionKeepsItsStatusAndHeaders(Throwable $exception, int $status, array $headers, ?string $body = null, ?string $hidden = null): void
    {
        $routes = new RouteCollection();
        $routes->add('boom', new Route('/boom', ['_controller' => static function () use ($exception): never {
            throw $exception;
        }]));

        $psr17 = new Psr17Factory();
        $kernel = new HttpKernel(
            new class implements ContainerInterface {
                public function get(string $id): mixed
                {
                    throw new RuntimeException('Unbound service: ' . $id);
                }

                public function has(string $id): bool
                {
                    return false;
                }
            },
            $routes,
            new RequestContext(),
            new HttpFoundationFactory(),
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
        );

        $response = $kernel->handle(new ServerRequest('GET', '/boom'));

        self::assertSame($status, $response->getStatusCode());

        foreach ($headers as $name => $value) {
            self::assertSame($value, $response->getHeaderLine($name));
        }

        if (null !== $body) {
            self::assertStringContainsString($body, (string) $response->getBody());
        }

        if (null !== $hidden) {
            self::assertStringNotContainsString($hidden, (string) $response->getBody());
        }
    }

    /**
     * @return iterable<string, array{0: Throwable, 1: int, 2: array<string, string>, 3?: string, 4?: string}>
     */
    public static function provideHttpExceptions(): iterable
    {
        yield 'not found' => [new NotFoundHttpException('gone'), 404, [], 'gone'];

        yield 'method not allowed' => [new MethodNotAllowedHttpException(['GET', 'HEAD']), 405, ['Allow' => 'GET, HEAD']];

        yield 'access denied' => [new AccessDeniedHttpException('no'), 403, []];

        yield 'server error hides the message' => [new ServiceUnavailableHttpException(30, 'db host 10.0.0.5 down'), 503, ['Retry-After' => '30'], 'Service Unavailable', '10.0.0.5'];
    }
}
