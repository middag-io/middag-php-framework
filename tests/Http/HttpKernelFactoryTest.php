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

use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\Contract\ResponseEmitterInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RequestContext;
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

    #[Test]
    public function aSecondRegisterLeavesTheBuilderUnchanged(): void
    {
        $container = new ContainerBuilder();
        HttpKernelFactory::register($container);
        $kernel = $container->getDefinition(HttpKernelFactory::KERNEL_ID);
        $definitions = $container->getDefinitions();
        $aliases = $container->getAliases();
        $parameters = $container->getParameterBag()->all();

        $container->setParameter('kernel.debug', true);
        HttpKernelFactory::register($container);

        self::assertSame($kernel, $container->getDefinition(HttpKernelFactory::KERNEL_ID));
        self::assertSame($definitions, $container->getDefinitions());
        self::assertSame($aliases, $container->getAliases());
        self::assertSame(['kernel.debug' => true] + $parameters, $container->getParameterBag()->all());
    }

    #[Test]
    public function aSecondRegisterSessionLeavesTheBuilderUnchanged(): void
    {
        $container = new ContainerBuilder();
        HttpKernelFactory::register($container);
        HttpKernelFactory::registerSession($container, SessionTarget::Standalone, ['flash_key' => '_acme_flashes']);
        $session = $container->getDefinition(HttpKernelFactory::SESSION_ID);
        $definitions = $container->getDefinitions();
        $parameters = $container->getParameterBag()->all();

        // A second call with other options, even an unknown one, changes nothing.
        HttpKernelFactory::registerSession($container, SessionTarget::Host, ['flash_key' => '_other_flashes', 'unknown' => true]);

        self::assertSame($session, $container->getDefinition(HttpKernelFactory::SESSION_ID));
        self::assertSame($definitions, $container->getDefinitions());
        self::assertSame($parameters, $container->getParameterBag()->all());
        self::assertSame('_acme_flashes', $container->getParameter(HttpKernelFactory::FLASH_KEY_PARAMETER));
    }

    /**
     * @param class-string $id
     */
    #[Test]
    #[DataProvider('hostBindings')]
    public function aServiceTheHostBoundFirstIsKept(string $id): void
    {
        $container = new ContainerBuilder();
        $host = $container->register($id, stdClass::class)->setPublic(true)->addTag('acme.host_binding');

        HttpKernelFactory::register($container);

        self::assertSame($host, $container->getDefinition($id));
        self::assertSame(stdClass::class, $container->getDefinition($id)->getClass());
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function hostBindings(): iterable
    {
        yield 'RouteCollection' => [RouteCollection::class];

        yield 'RequestContext' => [RequestContext::class];

        yield 'ExceptionRendererInterface' => [ExceptionRendererInterface::class];

        yield 'AuthenticatorInterface' => [AuthenticatorInterface::class];

        yield 'CapabilityCheckerInterface' => [CapabilityCheckerInterface::class];

        yield 'LoggerInterface' => [LoggerInterface::class];

        yield 'ResponseEmitterInterface' => [ResponseEmitterInterface::class];
    }

    #[Test]
    public function theKernelEmitsThroughTheHostsEmitterAndMatchesTheHostsRoutes(): void
    {
        $emitter = new RecordingResponseEmitter();
        $harness = KernelHarness::create()
            ->route('ping', '/ping', static fn (): JsonResponse => new JsonResponse(['pong' => true]))
            ->service(ResponseEmitterInterface::class, $emitter);
        $container = $harness->container();

        $response = $harness->handleRequest(Request::create('/ping'));
        $resolved = $container->get(ResponseEmitterInterface::class);
        self::assertInstanceOf(ResponseEmitterInterface::class, $resolved);
        $resolved->emit($response);

        self::assertSame($emitter, $resolved);
        self::assertSame([$response], $emitter->emitted);
        self::assertSame($harness->routes, $container->get(RouteCollection::class));
        self::assertSame($harness->context, $container->get(RequestContext::class));
    }
}

/**
 * @internal
 */
final class RecordingResponseEmitter implements ResponseEmitterInterface
{
    /** @var list<Response> */
    public array $emitted = [];

    public function emit(Response $response): void
    {
        $this->emitted[] = $response;
    }
}
