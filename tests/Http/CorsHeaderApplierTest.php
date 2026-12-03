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

use InvalidArgumentException;
use Middag\Framework\Http\Attribute\Cors;
use Middag\Framework\Http\Response\CorsHeaderApplier;
use Middag\Framework\Tests\Http\Fixture\CorsController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * #[Cors] sets per-route CORS headers on the actual-request response and on the
 * preflight answer: wildcard passes through, an allowlist echoes the matching
 * origin (with Vary), a disallowed origin or method gets none.
 *
 * @internal
 */
#[CoversClass(CorsHeaderApplier::class)]
#[CoversClass(Cors::class)]
final class CorsHeaderApplierTest extends TestCase
{
    public function testWildcardOriginPassesThrough(): void
    {
        $response = new Response('ok');

        CorsHeaderApplier::apply(new CorsController(), 'open', $this->request(null), $response);

        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        // Allow-Methods belongs to the preflight answer, not the actual response.
        self::assertFalse($response->headers->has('Access-Control-Allow-Methods'));
        self::assertNotContains('Origin', $response->getVary());
    }

    public function testAllowlistEchoesMatchingOriginAndVaries(): void
    {
        $response = new Response('ok');

        CorsHeaderApplier::apply(new CorsController(), 'restricted', $this->request('https://app.example'), $response);

        self::assertSame('https://app.example', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
        self::assertContains('Origin', $response->getVary());
    }

    public function testDisallowedOriginGetsNoCorsHeader(): void
    {
        $response = new Response('ok');

        CorsHeaderApplier::apply(new CorsController(), 'restricted', $this->request('https://evil.example'), $response);

        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
        // The answer depends on the origin, so caches must key on it.
        self::assertContains('Origin', $response->getVary());
    }

    public function testNoOpWhenActionHasNoAttribute(): void
    {
        $response = new Response('ok');

        CorsHeaderApplier::apply(new CorsController(), 'plain', $this->request('https://app.example'), $response);

        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    }

    public function testCredentialsWithWildcardOriginIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Cors(origins: ['*'], credentials: true);
    }

    public function testActualResponseEmitsExposeHeadersButNotThePreflightHeaders(): void
    {
        $controller = new class {
            #[Cors(origins: ['*'], methods: ['GET'], headers: ['X-Custom'], exposeHeaders: ['X-Total'], maxAge: 600)]
            public function action(): void {}
        };
        $response = new Response('ok');

        CorsHeaderApplier::apply($controller, 'action', $this->request(null), $response);

        self::assertSame('X-Total', $response->headers->get('Access-Control-Expose-Headers'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Headers'));
        self::assertFalse($response->headers->has('Access-Control-Max-Age'));
    }

    public function testPreflightEmitsMethodsHeadersAndMaxAge(): void
    {
        $cors = new Cors(origins: ['https://app.example'], methods: ['get', 'POST'], headers: ['X-Custom'], credentials: true, exposeHeaders: ['X-Total'], maxAge: 600);
        $response = new Response('', 204);

        CorsHeaderApplier::applyPreflight($cors, 'POST', $this->request('https://app.example'), $response);

        self::assertSame('https://app.example', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('GET, POST', $response->headers->get('Access-Control-Allow-Methods'));
        self::assertSame('X-Custom', $response->headers->get('Access-Control-Allow-Headers'));
        self::assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
        self::assertSame('600', $response->headers->get('Access-Control-Max-Age'));
        self::assertFalse($response->headers->has('Access-Control-Expose-Headers'));
    }

    public function testPreflightWithoutMethodsListsTheRequestedOne(): void
    {
        $response = new Response('', 204);

        CorsHeaderApplier::applyPreflight(new Cors(), 'PATCH', $this->request('https://any.example'), $response);

        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('PATCH', $response->headers->get('Access-Control-Allow-Methods'));
    }

    public function testPreflightForAnUnlistedMethodGetsNoCorsHeader(): void
    {
        $response = new Response('', 204);

        CorsHeaderApplier::applyPreflight(new Cors(methods: ['GET']), 'DELETE', $this->request('https://app.example'), $response);

        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Methods'));
    }

    private function request(?string $origin): Request
    {
        $request = Request::create('/');

        if ($origin !== null) {
            $request->headers->set('Origin', $origin);
        }

        return $request;
    }
}
