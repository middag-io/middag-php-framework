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

use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Cors;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\Session\ArraySession;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;

/**
 * An error response is a response like any other for the headers of the route:
 * `#[Cors]` and its `Vary: Origin`, and the Inertia `Vary: X-Inertia`, are on
 * the 401 of the gate, the 422 of a validation failure and a 500. `#[Cache]`
 * is Symfony's: it acts only on the statuses it lists as cacheable (200, 203,
 * 300, 301, 302, 304, 404, 410), so a 401, 422 or 500 carries neither a
 * `max-age` nor the `vary` of the attribute, by design; the framework adds
 * nothing of its own on top.
 *
 * @internal
 */
#[CoversNothing]
final class ErrorResponseHeadersTest extends TestCase
{
    private const string ORIGIN = 'https://app.example';

    #[Test]
    #[DataProvider('errors')]
    public function theRouteHeadersAreOnTheErrorResponse(string $path, int $status): void
    {
        $response = $this->send($path);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame(self::ORIGIN, $response->getHeaderLine('Access-Control-Allow-Origin'));

        $vary = array_map(trim(...), explode(',', $response->getHeaderLine('Vary')));
        self::assertContains('Origin', $vary);
        self::assertContains('X-Inertia', $vary);
        // #[Cache] is skipped whole on these statuses, its `vary` included.
        self::assertNotContains('Accept-Encoding', $vary);
    }

    #[Test]
    #[DataProvider('errors')]
    public function theCacheDirectivesAreNotSetOnANonCacheableStatus(string $path, int $status): void
    {
        $response = $this->send($path);

        self::assertSame($status, $response->getStatusCode());
        self::assertStringNotContainsString('max-age=600', $response->getHeaderLine('Cache-Control'));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function errors(): iterable
    {
        yield 'gate refusal' => ['/secret', Response::HTTP_UNAUTHORIZED];

        yield 'validation failure' => ['/invalid', Response::HTTP_UNPROCESSABLE_ENTITY];

        yield 'server error' => ['/broken', Response::HTTP_INTERNAL_SERVER_ERROR];
    }

    private function send(string $path): ResponseInterface
    {
        return KernelHarness::create()
            ->controller(ErrorHeadersProbe::class)
            ->route('secret', '/secret', [ErrorHeadersProbe::class, 'secret'], ['GET'])
            ->route('invalid', '/invalid', [ErrorHeadersProbe::class, 'invalid'], ['GET'])
            ->route('broken', '/broken', [ErrorHeadersProbe::class, 'broken'], ['GET'])
            ->authenticator(new SessionAuthenticator(new ArraySession()))
            ->handle((new ServerRequest('GET', $path))->withHeader('Accept', 'application/json')->withHeader('Origin', self::ORIGIN));
    }
}

/**
 * @internal
 */
#[Cors(origins: ['https://app.example'])]
final class ErrorHeadersProbe extends AbstractController
{
    #[Auth(login: true)]
    #[Cache(maxage: 600, vary: ['Accept-Encoding'])]
    public function secret(): Response
    {
        return new Response('secret');
    }

    #[Auth(login: false)]
    #[Cache(maxage: 600, vary: ['Accept-Encoding'])]
    public function invalid(): Response
    {
        throw new MiddagValidationException('Invalid.', ['title' => ['Required.']]);
    }

    #[Auth(login: false)]
    #[Cache(maxage: 600, vary: ['Accept-Encoding'])]
    public function broken(): Response
    {
        throw new RuntimeException('boom');
    }
}
