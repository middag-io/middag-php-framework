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

use Middag\Framework\Http\Attribute\Cors;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\EventListener\InertiaResponseListener;
use Middag\Framework\Tests\Http\Fixture\GatedController;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCapabilityChecker;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Every kernel-emitted response varies on X-Inertia, so a shared
 * cache never serves a document navigation a JSON page object (or vice versa)
 * for one URL. Covers both the happy path and a kernel-generated error.
 *
 * @internal
 */
#[CoversClass(InertiaResponseListener::class)]
final class KernelVaryTest extends TestCase
{
    #[Test]
    public function okResponseCarriesInertiaVary(): void
    {
        $response = $this->dispatch(requestPath: '/open');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('X-Inertia', $response->getHeaderLine('Vary'));
    }

    #[Test]
    public function notFoundResponseAlsoCarriesInertiaVary(): void
    {
        // No route matches /missing → 404; it must still carry the Vary header so
        // an error page is cached per request type too.
        $response = $this->dispatch(requestPath: '/missing');

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('X-Inertia', $response->getHeaderLine('Vary'));
    }

    /**
     * The same assertion on Symfony 7.4 and 8.x. 7.4's `CacheAttributeListener`
     * skips `#[Cache(vary: ...)]` once the response has a `Vary` header, so the
     * Inertia `Vary` is added after it (`kernel.response` -20, below the cache
     * listener at -10), and the cache `Vary` is not lost.
     */
    #[Test]
    public function aCacheVaryAndTheInertiaVaryAreBothOnTheResponse(): void
    {
        $response = $this->dispatch(requestPath: '/varied');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['Accept-Encoding', 'X-Inertia'], $this->vary($response));
    }

    #[Test]
    public function aCorsPolicyVaryDoesNotHideTheCacheVary(): void
    {
        $response = $this->dispatch(requestPath: '/varied-cors', origin: 'https://app.example');

        self::assertSame(['Accept-Encoding', 'Origin', 'X-Inertia'], $this->vary($response));
        self::assertSame('https://app.example', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    /**
     * @return list<string>
     */
    private function vary(ResponseInterface $response): array
    {
        $names = array_map(trim(...), explode(',', $response->getHeaderLine('Vary')));
        sort($names);

        return $names;
    }

    private function dispatch(string $requestPath, ?string $origin = null): ResponseInterface
    {
        $routes = new RouteCollection();
        $routes->add('open', new Route('/open', ['_controller' => [GatedController::class, 'open']]));
        $routes->add('varied', new Route('/varied', ['_controller' => [VaryProbe::class, 'varied']]));
        $routes->add('varied_cors', new Route('/varied-cors', ['_controller' => [VaryProbe::class, 'variedCors']]));

        $request = new ServerRequest('GET', $requestPath);

        if ($origin !== null) {
            $request = $request->withHeader('Origin', $origin);
        }

        return ContainerKernel::build(
            $routes,
            [GatedController::class, VaryProbe::class],
            static function (ContainerBuilder $container): void {
                $container->register(AuthenticatorInterface::class, StubAuthenticator::class)->setArguments([true])->setPublic(true);
                $container->register(CapabilityCheckerInterface::class, StubCapabilityChecker::class)->setPublic(true);
            },
        )->handle($request);
    }
}

/**
 * @internal
 */
final class VaryProbe extends AbstractController
{
    #[Cache(vary: ['Accept-Encoding'])]
    public function varied(): Response
    {
        return new Response('ok');
    }

    #[Cors(origins: ['https://app.example'])]
    #[Cache(vary: ['Accept-Encoding'])]
    public function variedCors(): Response
    {
        return new Response('ok');
    }
}
