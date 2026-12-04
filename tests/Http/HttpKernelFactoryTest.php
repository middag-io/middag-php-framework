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

use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * @internal
 */
#[CoversClass(HttpKernelFactory::class)]
final class HttpKernelFactoryTest extends TestCase
{
    #[Test]
    public function theCreatedKernelMatchesARouteAndAnswersOverPsr7(): void
    {
        $harness = KernelHarness::create()->route('ping', '/ping', static fn (): JsonResponse => new JsonResponse(['pong' => true]));

        $response = $harness->handle(new ServerRequest('GET', '/ping'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"pong":true}', (string) $response->getBody());
    }

    #[Test]
    public function theBasePathIsWrittenIntoTheSharedRequestContext(): void
    {
        $harness = KernelHarness::create()->route('home', '/home', static fn (): JsonResponse => new JsonResponse([]));

        // The entry point's base path is the request's: SCRIPT_NAME of the server params.
        $harness->handle(new ServerRequest('GET', '/app/index.php/home', [], null, '1.1', [
            'SCRIPT_NAME' => '/app/index.php',
            'SCRIPT_FILENAME' => '/var/www/app/index.php',
            'PHP_SELF' => '/app/index.php/home',
        ]));

        self::assertSame('/app/index.php', $harness->context->getBaseUrl());
    }

    #[Test]
    public function aCustomExceptionRendererReplacesTheDefaultErrorPage(): void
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
                return new Response('custom:' . $statusCode, $statusCode);
            }
        };

        $response = KernelHarness::create()->renderer($renderer)->handle(new ServerRequest('GET', '/missing'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('custom:404', (string) $response->getBody());
    }

    #[Test]
    public function aContainerBuildsTheKernelThroughTheFactory(): void
    {
        $container = new ContainerBuilder();
        $container->register(RouteCollection::class, RouteCollection::class);
        KernelPasses::register($container);
        $container->compile();

        self::assertInstanceOf(HttpKernelInterface::class, $container->get(HttpKernelFactory::KERNEL_ID));
        self::assertInstanceOf(HttpKernelInterface::class, $container->get(HttpKernelInterface::class));
    }
}
