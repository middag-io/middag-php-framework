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

use LogicException;
use Middag\Framework\Http\Response\CacheHeaderApplier;
use Middag\Framework\Tests\Http\Fixture\CachedController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;

/**
 * #[Cache] HTTP caching headers are applied to a cacheable response, ignored
 * otherwise, the way Symfony's CacheAttributeListener applies them: directives
 * the controller set win, class and method attributes combine, and arguments
 * that need the ExpressionLanguage are refused.
 *
 * @internal
 */
#[CoversClass(CacheHeaderApplier::class)]
final class CacheHeaderApplierTest extends TestCase
{
    public function testAppliesCacheHeadersFromTheAttribute(): void
    {
        $response = new Response('ok');

        $this->applyTo(new CachedController(), 'fresh', $response);

        self::assertSame(3600, $response->getMaxAge());
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertContains('Accept-Encoding', $response->getVary());
    }

    public function testNoOpWhenActionHasNoAttribute(): void
    {
        $response = new Response('ok');

        $this->applyTo(new CachedController(), 'plain', $response);

        self::assertNull($response->getMaxAge());
    }

    public function testNoOpForNonCacheableStatus(): void
    {
        $response = new Response('', 500);

        $this->applyTo(new CachedController(), 'fresh', $response);

        self::assertNull($response->getMaxAge());
    }

    public function testPrivateVisibilityIsApplied(): void
    {
        $controller = new class {
            #[Cache(public: false)]
            public function action(): void {}
        };
        $response = new Response('ok');

        $this->applyTo($controller, 'action', $response);

        self::assertTrue($response->headers->hasCacheControlDirective('private'));
    }

    public function testSharedMaxAgeMustRevalidateAndExpiresAreApplied(): void
    {
        $controller = new class {
            #[Cache(expires: '2030-01-01 00:00:00', smaxage: 60, mustRevalidate: true)]
            public function action(): void {}
        };
        $response = new Response('ok');

        $this->applyTo($controller, 'action', $response);

        self::assertSame('60', $response->headers->getCacheControlDirective('s-maxage'));
        self::assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
        self::assertNotNull($response->getExpires());
        self::assertSame('2030', $response->getExpires()->format('Y'));
    }

    public function testMaxAgeFromNumericStringIsCoerced(): void
    {
        $controller = new class {
            #[Cache(maxage: '120')]
            public function action(): void {}
        };
        $response = new Response('ok');

        $this->applyTo($controller, 'action', $response);

        self::assertSame(120, $response->getMaxAge());
    }

    public function testMaxAgeFromRelativeDateStringIsResolvedToSeconds(): void
    {
        $controller = new class {
            #[Cache(maxage: '+1 hour')]
            public function action(): void {}
        };
        $response = new Response('ok');

        $this->applyTo($controller, 'action', $response);

        // strtotime('+1 hour') - now ≈ 3600, allowing a few seconds of clock drift.
        self::assertGreaterThan(3590, $response->getMaxAge());
        self::assertLessThanOrEqual(3600, $response->getMaxAge());
    }

    public function testClassLevelAttributeIsUsedWhenTheMethodHasNone(): void
    {
        $controller = new #[Cache(maxage: 300)] class {
            public function action(): void {}
        };
        $response = new Response('ok');

        $this->applyTo($controller, 'action', $response);

        self::assertSame(300, $response->getMaxAge());
    }

    public function testDirectivesSetByTheControllerWin(): void
    {
        $controller = new class {
            #[Cache(expires: '+1 day', maxage: 3600, public: true, staleIfError: 30)]
            public function action(): void {}
        };
        $response = new Response('ok');
        $response->headers->set('Cache-Control', 'private, max-age=60');
        $response->headers->set('Expires', 'Thu, 01 Jan 2032 00:00:00 GMT');

        $this->applyTo($controller, 'action', $response);

        self::assertSame(60, $response->getMaxAge());
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertSame('30', $response->headers->getCacheControlDirective('stale-if-error'));
        self::assertSame('Thu, 01 Jan 2032 00:00:00 GMT', $response->headers->get('Expires'));
    }

    public function testStaleNoStoreDirectivesAreApplied(): void
    {
        $controller = new class {
            #[Cache(maxStale: 10, staleWhileRevalidate: '20', staleIfError: 30, noStore: true)]
            public function action(): void {}
        };
        $response = new Response('ok');

        $this->applyTo($controller, 'action', $response);

        self::assertSame('10', $response->headers->getCacheControlDirective('max-stale'));
        self::assertSame('20', $response->headers->getCacheControlDirective('stale-while-revalidate'));
        self::assertSame('30', $response->headers->getCacheControlDirective('stale-if-error'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testNoStoreFalseRemovesTheDirective(): void
    {
        $controller = new class {
            #[Cache(noStore: false)]
            public function action(): void {}
        };
        $response = new Response('ok');
        $response->headers->set('Cache-Control', 'no-store');

        $this->applyTo($controller, 'action', $response);

        self::assertFalse($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testClassAndMethodAttributesCombineAndTheMethodWins(): void
    {
        $controller = new #[Cache(maxage: 300, vary: ['Accept-Encoding'], staleIfError: 60)] class {
            #[Cache(maxage: 30, vary: ['Accept-Language'])]
            public function action(): void {}
        };
        $response = new Response('ok');

        $this->applyTo($controller, 'action', $response);

        self::assertSame(30, $response->getMaxAge());
        self::assertSame('60', $response->headers->getCacheControlDirective('stale-if-error'));
        self::assertSame(['Accept-Language', 'Accept-Encoding'], $response->getVary());
    }

    public function testOpposedNoStoreOnClassAndMethodFollowsSymfonyAndTheClassWins(): void
    {
        $classStores = new #[Cache(noStore: true)] class {
            #[Cache(noStore: false)]
            public function action(): void {}
        };
        $response = new Response('ok');
        $this->applyTo($classStores, 'action', $response);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $classAllows = new #[Cache(noStore: false)] class {
            #[Cache(noStore: true)]
            public function action(): void {}
        };
        $response = new Response('ok');
        $this->applyTo($classAllows, 'action', $response);
        self::assertFalse($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testOpposedVisibilityOnClassAndMethodKeepsTheMethods(): void
    {
        $controller = new #[Cache(public: true)] class {
            #[Cache(public: false)]
            public function action(): void {}
        };
        $response = new Response('ok');

        $this->applyTo($controller, 'action', $response);

        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function testVaryIsLeftAloneWhenTheResponseAlreadyVaries(): void
    {
        $response = new Response('ok');
        $response->setVary(['Cookie']);

        CacheHeaderApplier::apply(CacheHeaderApplier::attributes(new CachedController(), 'fresh'), $response, true);

        self::assertSame(['Cookie'], $response->getVary());
    }

    public function testExpressionArgumentsAreRefused(): void
    {
        $controller = new class {
            #[Cache(lastModified: 'post.updatedAt', etag: 'post.version')]
            public function action(): void {}
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('etag, lastModified');

        CacheHeaderApplier::attributes($controller, 'action');
    }

    private function applyTo(object $controller, string $method, Response $response): void
    {
        CacheHeaderApplier::apply(CacheHeaderApplier::attributes($controller, $method), $response, $response->hasVary());
    }
}
