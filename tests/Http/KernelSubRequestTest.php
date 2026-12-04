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

use ArrayObject;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\RouteMiddlewareInterface;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\Session\ArraySession;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A sub-request goes through the same kernel and the same `kernel.controller`
 * listeners as a main request, so the access gate and the route middleware
 * apply to a fragment too: a sub-request cannot read what a main request could
 * not.
 *
 * @internal
 */
#[CoversNothing]
final class KernelSubRequestTest extends TestCase
{
    #[Test]
    public function theGateRefusesASubRequestForAnonymousCaller(): void
    {
        $response = $this->subRequest('/secret', false, new ArrayObject());

        self::assertSame(401, $response->getStatusCode());
        self::assertNotSame('secret', $response->getContent());
    }

    #[Test]
    public function theGateLetsALoggedInSubRequestThrough(): void
    {
        $response = $this->subRequest('/secret', true, new ArrayObject());

        self::assertSame('secret', $response->getContent());
    }

    #[Test]
    public function routeMiddlewareRunsForASubRequest(): void
    {
        $ran = new ArrayObject();

        $response = $this->subRequest('/guarded', true, $ran);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['before'], $ran->getArrayCopy());
    }

    /**
     * @param ArrayObject<int, string> $ran
     */
    private function subRequest(string $path, bool $loggedIn, ArrayObject $ran): Response
    {
        $authenticator = new SessionAuthenticator(new ArraySession());

        if ($loggedIn) {
            $authenticator->login(7);
        }

        $harness = KernelHarness::create()
            ->controller(SubRequestProbe::class)
            ->route('secret', '/secret', [SubRequestProbe::class, 'secret'], ['GET'])
            ->route('guarded', '/guarded', [SubRequestProbe::class, 'guarded'], ['GET'], ['_middleware' => [SubRequestGuard::class]])
            ->authenticator($authenticator)
            ->build(static function (ContainerBuilder $container) use ($ran): void {
                $container->register(SubRequestGuard::class, SubRequestGuard::class)
                    ->setArguments([$ran])
                    ->addTag('middag.route_middleware');
            });

        $request = Request::create($path);
        $request->headers->set('Accept', 'application/json');

        return $harness->kernel()->handle($request, HttpKernelInterface::SUB_REQUEST);
    }
}

/**
 * @internal
 */
final readonly class SubRequestGuard implements RouteMiddlewareInterface
{
    /**
     * @param ArrayObject<int, string> $ran
     */
    public function __construct(private ArrayObject $ran) {}

    public function before(Request $request): Response
    {
        $this->ran->append('before');

        return new Response('refused', Response::HTTP_FORBIDDEN);
    }

    public function after(Request $request, Response $response): Response
    {
        return $response;
    }
}

/**
 * @internal
 */
final class SubRequestProbe extends AbstractController
{
    #[Auth(login: true)]
    public function secret(): Response
    {
        return new Response('secret');
    }

    public function guarded(): Response
    {
        return new Response('guarded');
    }
}
