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

use DateTimeImmutable;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\HttpKernel\EventListener\ControllerAttributesListener;

/**
 * `#[Cache]` is applied by Symfony's listener, wired by the framework: `etag`,
 * `lastModified` and, on Symfony 8.x, `if` produce their headers, and a
 * matching conditional request is answered with a 304 before the action runs.
 * The same assertions hold on 7.4 and 8.1; only `if` exists on 8.x alone.
 *
 * @internal
 */
#[CoversNothing]
final class CacheAttributeWiringTest extends TestCase
{
    private const string MODIFIED = '2026-01-02 03:04:05 UTC';

    protected function setUp(): void
    {
        WiringCacheController::$runs = 0;
    }

    #[Test]
    public function theEtagAndTheLastModifiedHeadersAreApplied(): void
    {
        $response = $this->get('/cached/7');

        self::assertSame(200, $response->getStatusCode());
        self::assertMatchesRegularExpression('/^"[0-9a-f]+"$/', $response->getHeaderLine('ETag'));
        self::assertSame('Fri, 02 Jan 2026 03:04:05 GMT', $response->getHeaderLine('Last-Modified'));
        self::assertSame(1, WiringCacheController::$runs);
    }

    #[Test]
    public function aMatchingIfNoneMatchIsA304BeforeTheActionRuns(): void
    {
        $etag = $this->get('/cached/7')->getHeaderLine('ETag');
        WiringCacheController::$runs = 0;

        $response = $this->get('/cached/7', ['If-None-Match' => $etag]);

        self::assertSame(304, $response->getStatusCode());
        self::assertSame(0, WiringCacheController::$runs);
    }

    #[Test]
    public function aMatchingIfModifiedSinceIsA304BeforeTheActionRuns(): void
    {
        $response = $this->get('/cached/7', ['If-Modified-Since' => 'Fri, 02 Jan 2026 03:04:05 GMT']);

        self::assertSame(304, $response->getStatusCode());
        self::assertSame(0, WiringCacheController::$runs);
    }

    #[Test]
    public function aDifferentEtagRunsTheAction(): void
    {
        $response = $this->get('/cached/7', ['If-None-Match' => '"stale"']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, WiringCacheController::$runs);
    }

    #[Test]
    public function theIfOptionSkipsTheCacheHeadersWhenItIsFalse(): void
    {
        if (!class_exists(ControllerAttributesListener::class)) {
            self::markTestSkipped('The `if` option of #[Cache] exists on Symfony 8.x only.');
        }

        $applied = $this->get('/conditional/1');
        $skipped = $this->get('/conditional/0');

        self::assertNotSame('', $applied->getHeaderLine('ETag'));
        self::assertSame('', $skipped->getHeaderLine('ETag'));
    }

    /**
     * @param array<string, string> $headers
     */
    private function get(string $path, array $headers = []): ResponseInterface
    {
        $harness = KernelHarness::create()
            ->controller(WiringCacheController::class)
            ->route('cached', '/cached/{id}', [WiringCacheController::class, 'cached'], ['GET'], ['when' => new DateTimeImmutable(self::MODIFIED)]);

        if (class_exists(ControllerAttributesListener::class)) {
            $harness->route('conditional', '/conditional/{flag}', [WiringCacheController::class, 'conditional'], ['GET']);
        }

        return $harness->handle(new ServerRequest('GET', $path, $headers));
    }
}

/**
 * @internal
 */
final class WiringCacheController
{
    public static int $runs = 0;

    #[Cache(lastModified: 'when', etag: 'id')]
    public function cached(): Response
    {
        ++self::$runs;

        return new Response('cached');
    }

    /**
     * The `if` argument exists on Symfony 8.x only; an attribute argument is
     * read when the attribute is instantiated, which the listener does for the
     * actions it serves, so this action is requested on 8.x only.
     */
    #[Cache(etag: 'flag', if: 'flag == "1"')]
    public function conditional(): Response
    {
        return new Response('conditional');
    }
}
