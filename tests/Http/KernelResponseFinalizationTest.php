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

use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\HttpKernel;
use Middag\Framework\Http\Response\CacheHeaderApplier;
use Middag\Framework\Http\Response\CorsHeaderApplier;
use Middag\Framework\Http\Routing\RouteMiddlewareStack;
use Middag\Framework\Http\Session\ArraySession;
use Middag\Framework\Tests\Http\Fixture\FinalizedResponseController;
use Middag\Framework\Tests\Http\Fixture\GatedController;
use Middag\Framework\Tests\Http\Fixture\GroupMiddleware;
use Middag\Framework\Tests\Http\Fixture\RedirectMiddleware;
use Middag\Framework\Tests\Http\Fixture\RefusingPreHandleController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The kernel finalizes every response the way Symfony's response listeners do:
 * a CORS preflight is answered only for a route carrying #[Cors], #[Cors] and
 * #[Cache] headers reach error responses too, #[Cache] leaves what the
 * controller set alone, and Response::prepare() runs before the PSR-7 bridge.
 *
 * @internal
 */
#[CoversClass(HttpKernel::class)]
#[CoversClass(CorsHeaderApplier::class)]
#[CoversClass(CacheHeaderApplier::class)]
final class KernelResponseFinalizationTest extends TestCase
{
    private const string ORIGIN = 'https://app.example';

    protected function setUp(): void
    {
        FinalizedResponseController::$runs = 0;
    }

    #[Test]
    public function preflightIsAnsweredWithTheRoutePolicyBeforeAuthentication(): void
    {
        // The route accepts only PUT and its action requires login: the
        // preflight is matched with the requested method and answered before
        // the gate, from the class-level #[Cors].
        $response = $this->send($this->preflight('/secret', 'PUT'), $this->loggedOut());

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame(self::ORIGIN, $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('POST, PUT', $response->getHeaderLine('Access-Control-Allow-Methods'));
        self::assertSame('Content-Type, X-Requested-With', $response->getHeaderLine('Access-Control-Allow-Headers'));
        self::assertSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));
        self::assertSame('600', $response->getHeaderLine('Access-Control-Max-Age'));
        self::assertStringContainsString('Origin', $response->getHeaderLine('Vary'));
        self::assertFalse($response->hasHeader('Access-Control-Expose-Headers'));
    }

    #[Test]
    public function preflightFromAnUnlistedOriginGetsNoCorsHeader(): void
    {
        $request = $this->preflight('/tickets', 'POST')->withHeader('Origin', 'https://evil.example');

        $response = $this->send($request);

        self::assertSame(204, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
        self::assertFalse($response->hasHeader('Access-Control-Allow-Methods'));
        self::assertStringContainsString('Origin', $response->getHeaderLine('Vary'));
    }

    #[Test]
    public function preflightForAMethodOutsideThePolicyGetsNoCorsHeader(): void
    {
        // DELETE is not in the class #[Cors] methods: no CORS header, so the
        // browser refuses the actual request.
        $response = $this->send($this->preflight('/tickets', 'DELETE'));

        self::assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function preflightWithAWildcardPolicyListsTheRequestedMethod(): void
    {
        $response = $this->send($this->preflight('/open', 'GET'));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('GET', $response->getHeaderLine('Access-Control-Allow-Methods'));
        self::assertFalse($response->hasHeader('Access-Control-Allow-Credentials'));
    }

    #[Test]
    public function optionsOnARouteWithoutCorsIsMatchedLikeAnyOtherMethod(): void
    {
        $response = $this->send($this->preflight('/plain', 'GET'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET', $response->getHeaderLine('Allow'));
        self::assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function optionsWithoutTheRequestMethodHeaderIsNotAPreflight(): void
    {
        $request = (new ServerRequest('OPTIONS', '/tickets'))->withHeader('Origin', self::ORIGIN);

        $response = $this->send($request);

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('POST', $response->getHeaderLine('Allow'));
    }

    #[Test]
    public function optionsOnAnUnknownPathIsNotFound(): void
    {
        $response = $this->send($this->preflight('/nowhere', 'GET'));

        self::assertSame(404, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function actualResponseCarriesTheOriginButNotThePreflightHeaders(): void
    {
        $response = $this->send($this->api('POST', '/tickets'));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(self::ORIGIN, $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));
        self::assertSame('X-Total', $response->getHeaderLine('Access-Control-Expose-Headers'));
        self::assertFalse($response->hasHeader('Access-Control-Max-Age'));
        self::assertFalse($response->hasHeader('Access-Control-Allow-Methods'));
    }

    #[Test]
    public function validationErrorCarriesTheCorsHeaders(): void
    {
        $response = $this->send($this->api('POST', '/invalid'));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(self::ORIGIN, $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function serverErrorCarriesTheCorsHeaders(): void
    {
        $response = $this->send($this->api('POST', '/broken'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(self::ORIGIN, $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function authGateRefusalCarriesTheCorsHeaders(): void
    {
        $response = $this->send($this->api('PUT', '/secret'), $this->loggedOut());

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(self::ORIGIN, $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function cacheAttributeLeavesTheControllerDirectivesAlone(): void
    {
        $response = $this->send(new ServerRequest('GET', '/cached'));
        $cacheControl = $response->getHeaderLine('Cache-Control');

        self::assertStringContainsString('max-age=60', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
        self::assertStringContainsString('stale-while-revalidate=30', $cacheControl);
        self::assertStringContainsString('Accept-Encoding', $response->getHeaderLine('Vary'));
        self::assertStringContainsString('X-Inertia', $response->getHeaderLine('Vary'));
    }

    #[Test]
    public function cacheAttributeReachesACacheableErrorResponse(): void
    {
        $response = $this->send(new ServerRequest('GET', '/missing'));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('max-age=3600', $response->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function expressionCacheArgumentIsRefusedBeforeTheActionRuns(): void
    {
        $response = $this->send(new ServerRequest('GET', '/tagged'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(0, FinalizedResponseController::$runs);
    }

    #[Test]
    public function cacheAttributeReachesTheActionResponseThroughARouteMiddleware(): void
    {
        $response = $this->send(new ServerRequest('GET', '/shared-chained/7'));

        self::assertSame('shared 7', (string) $response->getBody());
        self::assertSame('group', $response->getHeaderLine('X-Chain'));
        self::assertStringContainsString('s-maxage=600', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('public', $response->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function preHandleRefusalGetsNoCacheHeader(): void
    {
        // The refusal has a cacheable status, but the call never reached the
        // action: a shared cache must not keep it under the action's policy.
        $response = $this->send(new ServerRequest('GET', '/refused'));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringNotContainsString('public', $response->getHeaderLine('Cache-Control'));
        self::assertStringNotContainsString('s-maxage', $response->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function routeMiddlewareRedirectGetsNoCacheHeader(): void
    {
        $response = $this->send(new ServerRequest('GET', '/shared-guarded/7'));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/login', $response->getHeaderLine('Location'));
        self::assertStringNotContainsString('public', $response->getHeaderLine('Cache-Control'));
        self::assertStringNotContainsString('s-maxage', $response->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function uncoercibleRouteValueGetsNoCacheHeader(): void
    {
        $response = $this->send(new ServerRequest('GET', '/shared/abc'));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringNotContainsString('public', $response->getHeaderLine('Cache-Control'));
        self::assertStringNotContainsString('s-maxage', $response->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function headRequestGetsTheHeadersWithoutTheBody(): void
    {
        $response = $this->send(new ServerRequest('HEAD', '/page'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame('text/html; charset=UTF-8', $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function plainResponseGetsAContentTypeWithCharset(): void
    {
        $response = $this->send(new ServerRequest('GET', '/page'));

        self::assertSame('<p>page</p>', (string) $response->getBody());
        self::assertSame('text/html; charset=UTF-8', $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function cookiesAreSecureByDefaultOnHttps(): void
    {
        $response = $this->send(new ServerRequest('GET', 'https://example.test/page', [], null, '1.1', ['HTTPS' => 'on']));

        self::assertStringContainsString('secure', strtolower($response->getHeaderLine('Set-Cookie')));
    }

    private function preflight(string $path, string $method): ServerRequest
    {
        return (new ServerRequest('OPTIONS', $path))
            ->withHeader('Origin', self::ORIGIN)
            ->withHeader('Access-Control-Request-Method', $method);
    }

    private function api(string $method, string $path): ServerRequest
    {
        return (new ServerRequest($method, $path))
            ->withHeader('Origin', self::ORIGIN)
            ->withHeader('Accept', 'application/json');
    }

    private function loggedOut(): SessionAuthenticator
    {
        return new SessionAuthenticator(new ArraySession());
    }

    private function send(ServerRequest $request, ?AuthenticatorInterface $authenticator = null): ResponseInterface
    {
        $routes = new RouteCollection();
        $action = static fn (string $method): array => ['_controller' => [FinalizedResponseController::class, $method]];
        $routes->add('create', new Route('/tickets', $action('create'), methods: ['POST']));
        $routes->add('invalid', new Route('/invalid', $action('invalid'), methods: ['POST']));
        $routes->add('broken', new Route('/broken', $action('broken'), methods: ['POST']));
        $routes->add('secret', new Route('/secret', $action('secret'), methods: ['PUT']));
        $routes->add('open', new Route('/open', $action('open'), methods: ['GET']));
        $routes->add('cached', new Route('/cached', $action('cached'), methods: ['GET']));
        $routes->add('missing', new Route('/missing', $action('missing'), methods: ['GET']));
        $routes->add('tagged', new Route('/tagged', $action('tagged'), methods: ['GET']));
        $routes->add('page', new Route('/page', $action('page'), methods: ['GET']));
        $routes->add('shared', new Route('/shared/{id}', $action('shared'), methods: ['GET']));
        $routes->add('shared_chained', new Route('/shared-chained/{id}', [
            ...$action('shared'),
            RouteMiddlewareStack::MIDDLEWARE_DEFAULT => [GroupMiddleware::class],
        ], methods: ['GET']));
        $routes->add('shared_guarded', new Route('/shared-guarded/{id}', [
            ...$action('shared'),
            RouteMiddlewareStack::MIDDLEWARE_DEFAULT => [RedirectMiddleware::class],
        ], methods: ['GET']));
        $routes->add('refused', new Route('/refused', ['_controller' => [RefusingPreHandleController::class, 'shared']], methods: ['GET']));
        $routes->add('plain', new Route('/plain', ['_controller' => [GatedController::class, 'plain']], methods: ['GET']));

        $psr17 = new Psr17Factory();
        $kernel = new HttpKernel(
            $this->container($authenticator),
            $routes,
            new RequestContext(),
            new HttpFoundationFactory(),
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
        );

        return $kernel->handle($request);
    }

    private function container(?AuthenticatorInterface $authenticator): ContainerInterface
    {
        return new readonly class($authenticator) implements ContainerInterface {
            public function __construct(private ?AuthenticatorInterface $authenticator) {}

            public function get(string $id): mixed
            {
                if (in_array($id, [FinalizedResponseController::class, GatedController::class, RefusingPreHandleController::class], true)) {
                    return new $id();
                }

                if ($id === AuthenticatorInterface::class && $this->authenticator instanceof AuthenticatorInterface) {
                    return $this->authenticator;
                }

                throw new RuntimeException('Unbound service: ' . $id);
            }

            public function has(string $id): bool
            {
                return in_array($id, [FinalizedResponseController::class, GatedController::class, RefusingPreHandleController::class], true)
                    || ($id === AuthenticatorInterface::class && $this->authenticator instanceof AuthenticatorInterface);
            }
        };
    }
}
