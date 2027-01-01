<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\EventListener;

use Middag\Framework\Exception\MiddagAuthenticationException;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Attribute\Cors;
use Middag\Framework\Http\EventListener\CorsListener;
use Middag\Framework\Tests\Http\EventListener\Support\KernelBuilder;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * `#[Cors]` through events: the preflight is answered at `kernel.request` 250
 * before the gate; a refused preflight is a 204 with no `Access-Control-Allow-*`
 * header; a policy without headers sends no `Access-Control-Allow-Headers`; the
 * policy's headers are on error responses (401, 422, 500) too.
 *
 * @internal
 */
#[CoversClass(CorsListener::class)]
final class CorsListenerTest extends TestCase
{
    private const string ORIGIN = 'https://app.example.test';

    private int $actionCalls = 0;

    #[Test]
    public function aPreflightOfTheRoutePolicyIsAnsweredBeforeTheGate(): void
    {
        $gateRan = false;
        $builder = $this->builder();
        $builder->dispatcher->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use (&$gateRan): void {
            $gateRan = true;
            $event->setResponse(new Response('login', 401));
        }, 128);

        $response = $this->preflight($builder, '/api/items', self::ORIGIN, 'POST');

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(self::ORIGIN, $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('POST', $response->headers->get('Access-Control-Allow-Methods'));
        self::assertSame('X-Custom, Content-Type', $response->headers->get('Access-Control-Allow-Headers'));
        self::assertSame('600', $response->headers->get('Access-Control-Max-Age'));
        self::assertFalse($gateRan, 'the preflight never reaches the access gate');
        self::assertSame(0, $this->actionCalls);
    }

    #[Test]
    public function aRefusedOriginIsA204WithoutCorsHeaders(): void
    {
        $response = $this->preflight($this->builder(), '/api/items', 'https://evil.example.test', 'POST');

        self::assertSame(204, $response->getStatusCode());
        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Methods'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Headers'));
        self::assertContains('Origin', $response->getVary());
    }

    #[Test]
    public function aRefusedMethodIsA204WithoutCorsHeaders(): void
    {
        // The route accepts PUT, the policy lists only POST.
        $response = $this->preflight($this->builder(), '/api/items', self::ORIGIN, 'PUT');

        self::assertSame(204, $response->getStatusCode());
        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Methods'));
    }

    #[Test]
    public function aPolicyWithoutHeadersSendsNoAllowHeaders(): void
    {
        $response = $this->preflight($this->builder(), '/api/bare', self::ORIGIN, 'GET');

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(self::ORIGIN, $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('GET', $response->headers->get('Access-Control-Allow-Methods'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Headers'));
        self::assertFalse($response->headers->has('Access-Control-Max-Age'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
    }

    #[Test]
    public function aRouteWithoutThePolicyGetsNoPreflightAnswer(): void
    {
        $response = $this->preflight($this->builder(), '/api/plain', self::ORIGIN, 'GET');

        // Matched like any other method: OPTIONS is not allowed on the route.
        self::assertSame(405, $response->getStatusCode());
        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function anOptionsRequestWithoutPreflightHeadersIsNotAPreflight(): void
    {
        $builder = $this->builder();
        $response = $builder->build()->handle(Request::create('/api/items', 'OPTIONS'), HttpKernelInterface::MAIN_REQUEST, true);

        self::assertSame(405, $response->getStatusCode());
    }

    #[Test]
    public function aNonOptionsRequestWithPreflightHeadersIsNotAPreflight(): void
    {
        $request = Request::create('/api/bare', 'GET', server: [
            'HTTP_ORIGIN' => self::ORIGIN,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);

        $response = $this->builder()->build()->handle($request, HttpKernelInterface::MAIN_REQUEST, true);

        // The action ran: a preflight answer would be an empty 204.
        self::assertNotSame(204, $response->getStatusCode());
        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function anOptionsRequestWithoutAnOriginIsNotAPreflight(): void
    {
        $request = Request::create('/api/items', 'OPTIONS', server: ['HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);

        $response = $this->builder()->build()->handle($request, HttpKernelInterface::MAIN_REQUEST, true);

        self::assertSame(405, $response->getStatusCode());
    }

    #[Test]
    public function theActualResponseCarriesTheHeadersAndVary(): void
    {
        $response = $this->actual($this->builder(), '/api/ok');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::ORIGIN, $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
        self::assertSame('X-Total', $response->headers->get('Access-Control-Expose-Headers'));
        self::assertContains('Origin', $response->getVary());
    }

    #[Test]
    public function anOriginOutsideThePolicyGetsNoHeadersOnTheActualResponse(): void
    {
        $response = $this->actual($this->builder(), '/api/ok', 'https://evil.example.test');

        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        self::assertContains('Origin', $response->getVary());
    }

    #[Test]
    public function aWildcardPolicyEchoesAStarOnTheActualResponse(): void
    {
        $response = $this->actual($this->builder(), '/api/wild', 'https://client.example.test');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
    }

    #[Test]
    public function aRequestWithoutAnOriginGetsNoCorsHeadersFromAnOriginList(): void
    {
        $request = Request::create('/api/ok', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $this->builder()->build()->handle($request, HttpKernelInterface::MAIN_REQUEST, true);

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Methods'));
    }

    #[Test]
    public function aRequestWithoutAnOriginGetsNoCorsHeadersFromAWildcardPolicy(): void
    {
        $request = Request::create('/api/wild', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $this->builder()->build()->handle($request, HttpKernelInterface::MAIN_REQUEST, true);

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        self::assertFalse($response->headers->has('Access-Control-Expose-Headers'));
    }

    #[Test]
    public function aPreflightReadsThePolicyWithoutBuildingTheController(): void
    {
        CorsServiceController::$built = 0;

        $harness = KernelHarness::create()
            ->route('svc', '/svc', ['cors.service_controller', 'action'], ['POST'])
            ->configure(static function (ContainerBuilder $container): void {
                $container->register('cors.service_controller', CorsServiceController::class)
                    ->addTag('controller.service_arguments');
            })
            ->build();

        $response = $harness->handleRequest(Request::create('/svc', 'OPTIONS', server: [
            'HTTP_ORIGIN' => self::ORIGIN,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(self::ORIGIN, $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame(0, CorsServiceController::$built, 'the preflight never builds the controller');
    }

    #[Test]
    public function errorResponsesCarryTheHeadersToo(): void
    {
        foreach (['/api/unauthorized' => 401, '/api/invalid' => 422, '/api/limited' => 429, '/api/broken' => 500] as $path => $status) {
            $response = $this->actual($this->builder(), $path);

            self::assertSame($status, $response->getStatusCode(), $path);
            self::assertSame(self::ORIGIN, $response->headers->get('Access-Control-Allow-Origin'), $path);
            self::assertContains('Origin', $response->getVary(), $path);
        }
    }

    #[Test]
    public function theGlobalPolicyAddsHeadersToARouteWithoutOneAndNeverAnswersAPreflight(): void
    {
        $global = new Cors(origins: ['https://global.example.test']);

        $actual = $this->actual($this->builder($global), '/api/plain', 'https://global.example.test');
        self::assertSame('https://global.example.test', $actual->headers->get('Access-Control-Allow-Origin'));

        $routePolicyWins = $this->actual($this->builder($global), '/api/ok', 'https://global.example.test');
        self::assertFalse($routePolicyWins->headers->has('Access-Control-Allow-Origin'), 'the route policy wins over the global one');

        $preflight = $this->preflight($this->builder($global), '/api/plain', 'https://global.example.test', 'GET');
        self::assertSame(405, $preflight->getStatusCode(), 'the global policy only adds headers');
    }

    /**
     * A browser refuses `*` in the answer of a route with credentials.
     */
    #[Test]
    public function aGlobalPolicyForEverySiteLeavesThePreflightOfARouteAsItIs(): void
    {
        $global = new Cors(origins: ['*'], exposeHeaders: ['X-Global']);

        $allowed = $this->preflight($this->builder($global), '/api/ok', self::ORIGIN, 'GET');
        self::assertSame(204, $allowed->getStatusCode());
        self::assertSame(self::ORIGIN, $allowed->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('true', $allowed->headers->get('Access-Control-Allow-Credentials'));
        self::assertFalse($allowed->headers->has('Access-Control-Expose-Headers'));
        self::assertContains('Origin', $allowed->getVary());

        $refused = $this->preflight($this->builder($global), '/api/ok', 'https://other.example.test', 'GET');
        self::assertFalse($refused->headers->has('Access-Control-Allow-Origin'), 'a site that the route does not name');
    }

    private function builder(?Cors $global = null): KernelBuilder
    {
        $calls = &$this->actionCalls;

        $controller = new class($calls) {
            public function __construct(public int &$calls) {}

            #[Cors(origins: ['https://app.example.test'], methods: ['POST'], headers: ['X-Custom', 'Content-Type'], maxAge: 600)]
            public function items(): Response
            {
                ++$this->calls;

                return new Response('items');
            }

            #[Cors(origins: ['https://app.example.test'])]
            public function bare(): Response
            {
                ++$this->calls;

                return new Response('bare');
            }

            public function plain(): Response
            {
                return new Response('plain');
            }

            #[Cors(origins: ['https://app.example.test'], credentials: true, exposeHeaders: ['X-Total'])]
            public function ok(): Response
            {
                return new Response('ok');
            }

            #[Cors(origins: ['*'])]
            public function wild(): Response
            {
                return new Response('wild');
            }

            #[Cors(origins: ['https://app.example.test'])]
            public function unauthorized(): never
            {
                throw new MiddagAuthenticationException('login');
            }

            #[Cors(origins: ['https://app.example.test'])]
            public function invalid(): never
            {
                throw new MiddagValidationException('bad', ['f' => 'x']);
            }

            #[Cors(origins: ['https://app.example.test'])]
            public function limited(): never
            {
                throw new TooManyRequestsHttpException(30);
            }

            #[Cors(origins: ['https://app.example.test'])]
            public function broken(): never
            {
                throw new RuntimeException('boom');
            }
        };

        $builder = (new KernelBuilder())->withErrorPipeline();

        foreach ([
            'items' => ['/api/items', ['POST', 'PUT']],
            'bare' => ['/api/bare', ['GET']],
            'plain' => ['/api/plain', ['GET']],
            'ok' => ['/api/ok', ['GET']],
            'wild' => ['/api/wild', ['GET']],
            'unauthorized' => ['/api/unauthorized', ['GET']],
            'invalid' => ['/api/invalid', ['GET']],
            'limited' => ['/api/limited', ['GET']],
            'broken' => ['/api/broken', ['GET']],
        ] as $method => [$path, $methods]) {
            $builder->route($method, $path, 'placeholder', $methods);
            $builder->routes->get($method)?->setDefault('_controller', [$controller, $method]);
        }

        $builder->dispatcher->addListener(KernelEvents::REQUEST, [$cors = new CorsListener($builder->routes, $builder->context, global: $global), 'onRequest'], 250);
        $builder->dispatcher->addListener(KernelEvents::RESPONSE, [$cors, 'onResponse'], 0);

        return $builder;
    }

    private function preflight(KernelBuilder $builder, string $path, string $origin, string $method): Response
    {
        $request = Request::create($path, 'OPTIONS', server: [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => $method,
        ]);

        return $builder->build()->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
    }

    private function actual(KernelBuilder $builder, string $path, string $origin = self::ORIGIN): Response
    {
        $request = Request::create($path, 'GET', server: ['HTTP_ORIGIN' => $origin, 'HTTP_ACCEPT' => 'application/json']);

        return $builder->build()->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
    }
}

/**
 * A controller registered under a service id that is not its class.
 *
 * @internal
 */
final class CorsServiceController
{
    public static int $built = 0;

    public function __construct()
    {
        ++self::$built;
    }

    #[Cors(origins: ['https://app.example.test'], methods: ['POST'])]
    public function action(): Response
    {
        return new Response('svc');
    }
}
