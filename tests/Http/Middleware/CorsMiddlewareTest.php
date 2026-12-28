<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Middleware;

use InvalidArgumentException;
use Middag\Framework\Http\Attribute\Cors;
use Middag\Framework\Http\EventListener\CorsListener;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The cross-origin policy on the real response, as the route's `#[Cors]`
 * declares it and the kernel's CORS listener applies it.
 *
 * @internal
 */
#[CoversClass(CorsListener::class)]
final class CorsMiddlewareTest extends TestCase
{
    #[Test]
    public function disallowedOriginGetsNoCorsHeader(): void
    {
        $response = $this->get('/allowlist', 'https://evil.test');

        self::assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function credentialedAllowListEchoesOriginWithVaryAndCredentials(): void
    {
        $response = $this->get('/credentialed', 'https://app.test');

        self::assertSame('https://app.test', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));
        self::assertStringContainsString('Origin', $response->getHeaderLine('Vary'));
    }

    #[Test]
    public function rejectsWildcardOriginCombinedWithCredentials(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Cors(['*'], credentials: true);
    }

    #[Test]
    public function correctsAPreflightStyleResponseFromTheInnerHandler(): void
    {
        // An action that answered with a wildcard (ACAO: *): the policy
        // overwrites it so the route's credentialed allow-list wins.
        $response = $this->get('/wildcard-answer', 'https://app.test', 'OPTIONS');

        self::assertSame('https://app.test', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));
    }

    private function get(string $path, ?string $origin, string $method = 'GET'): ResponseInterface
    {
        $request = new ServerRequest($method, $path);

        if ($origin !== null) {
            $request = $request->withHeader('Origin', $origin);
        }

        return KernelHarness::create()
            ->controller(CorsMiddlewareProbe::class)
            ->route('wildcard', '/wildcard', [CorsMiddlewareProbe::class, 'wildcard'])
            ->route('allowlist', '/allowlist', [CorsMiddlewareProbe::class, 'allowlist'])
            ->route('credentialed', '/credentialed', [CorsMiddlewareProbe::class, 'credentialed'])
            ->route('wildcard_answer', '/wildcard-answer', [CorsMiddlewareProbe::class, 'wildcardAnswer'])
            ->handle($request);
    }
}

/**
 * @internal
 */
final class CorsMiddlewareProbe
{
    #[Cors(origins: ['*'], methods: ['GET', 'POST'])]
    public function wildcard(): Response
    {
        return new Response('ok');
    }

    #[Cors(origins: ['https://app.test'])]
    public function allowlist(): Response
    {
        return new Response('ok');
    }

    #[Cors(origins: ['https://app.test'], credentials: true)]
    public function credentialed(): Response
    {
        return new Response('ok');
    }

    #[Cors(origins: ['https://app.test'], credentials: true)]
    public function wildcardAnswer(): Response
    {
        return new Response('', 204, ['Access-Control-Allow-Origin' => '*']);
    }
}
