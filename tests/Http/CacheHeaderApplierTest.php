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

use Composer\InstalledVersions;
use Middag\Framework\Tests\Http\Fixture\CachedController;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\HttpKernel\EventListener\ControllerAttributesListener;

/**
 * #[Cache] HTTP caching headers are applied to a cacheable response, ignored
 * otherwise, by Symfony's CacheAttributeListener in the framework's kernel:
 * directives the controller set win, class and method attributes combine, and an
 * expression that cannot be evaluated stops the request before the action.
 *
 * @internal
 */
#[CoversNothing]
final class CacheHeaderApplierTest extends TestCase
{
    public static int $actionCalls = 0;

    protected function setUp(): void
    {
        self::$actionCalls = 0;
    }

    public function testAppliesCacheHeadersFromTheAttribute(): void
    {
        $response = $this->call(CachedController::class, 'fresh');

        self::assertSame(3600, $response->getMaxAge());
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertContains('Accept-Encoding', $response->getVary());
    }

    public function testNoOpWhenActionHasNoAttribute(): void
    {
        $response = $this->call(CachedController::class, 'plain');

        self::assertNull($response->getMaxAge());
    }

    public function testNoOpForNonCacheableStatus(): void
    {
        $response = $this->call(CacheProbe::class, 'serverError');

        self::assertSame(500, $response->getStatusCode());
        self::assertNull($response->getMaxAge());
    }

    public function testPrivateVisibilityIsApplied(): void
    {
        $response = $this->call(CacheProbe::class, 'private');

        self::assertTrue($response->headers->hasCacheControlDirective('private'));
    }

    public function testSharedMaxAgeMustRevalidateAndExpiresAreApplied(): void
    {
        $response = $this->call(CacheProbe::class, 'shared');

        self::assertSame('60', $response->headers->getCacheControlDirective('s-maxage'));
        self::assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
        self::assertNotNull($response->getExpires());
        self::assertSame('2030', $response->getExpires()->format('Y'));
    }

    public function testMaxAgeFromNumericStringIsCoerced(): void
    {
        $response = $this->call(CacheProbe::class, 'numericMaxAge');

        self::assertSame(120, $response->getMaxAge());
    }

    public function testMaxAgeFromRelativeDateStringIsResolvedToSeconds(): void
    {
        $response = $this->call(CacheProbe::class, 'relativeMaxAge');

        // strtotime('+1 hour') - now ≈ 3600, allowing a few seconds of clock drift.
        self::assertGreaterThan(3590, $response->getMaxAge());
        self::assertLessThanOrEqual(3600, $response->getMaxAge());
    }

    public function testClassLevelAttributeIsUsedWhenTheMethodHasNone(): void
    {
        $response = $this->call(CacheClassLevel::class, 'action');

        self::assertSame(300, $response->getMaxAge());
    }

    public function testDirectivesSetByTheControllerWin(): void
    {
        $response = $this->call(CacheProbe::class, 'controllerWins');

        self::assertSame(60, $response->getMaxAge());
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertSame('30', $response->headers->getCacheControlDirective('stale-if-error'));
        self::assertSame('Thu, 01 Jan 2032 00:00:00 GMT', $response->headers->get('Expires'));
    }

    public function testStaleNoStoreDirectivesAreApplied(): void
    {
        $response = $this->call(CacheProbe::class, 'stale');

        self::assertSame('10', $response->headers->getCacheControlDirective('max-stale'));
        self::assertSame('20', $response->headers->getCacheControlDirective('stale-while-revalidate'));
        self::assertSame('30', $response->headers->getCacheControlDirective('stale-if-error'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testNoStoreFalseRemovesTheDirective(): void
    {
        $response = $this->call(CacheProbe::class, 'noStoreFalse');

        self::assertFalse($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testClassAndMethodAttributesCombineAndTheMethodWins(): void
    {
        $response = $this->call(CacheClassAndMethod::class, 'action');

        self::assertSame(30, $response->getMaxAge());
        self::assertSame('60', $response->headers->getCacheControlDirective('stale-if-error'));

        // 7.4 merges the class's vary into the method's; 8.x dispatches one event
        // per attribute (method first), so until it merged the vary of an
        // attribute into the one the response carries it kept only the method's.
        self::assertSame(
            class_exists(ControllerAttributesListener::class) && !$this->symfonyMergesTheVaryOfAnAttribute() ? ['Accept-Language'] : ['Accept-Language', 'Accept-Encoding'],
            $this->varyWithoutInertia($response),
        );
    }

    /**
     * Symfony decides which attribute wins: 8.x applies them in reverse (method
     * first, class last), so the class wins; 7.4's `CacheAttributeListener`
     * applies class then method, so the method wins. The framework does not
     * wrap either listener, so the test follows the installed line.
     */
    public function testOpposedNoStoreOnClassAndMethodFollowsSymfony(): void
    {
        $classWins = class_exists(ControllerAttributesListener::class);

        $response = $this->call(CacheClassStores::class, 'action');
        self::assertSame($classWins, $response->headers->hasCacheControlDirective('no-store'));

        $response = $this->call(CacheClassAllows::class, 'action');
        self::assertSame(!$classWins, $response->headers->hasCacheControlDirective('no-store'));
    }

    public function testOpposedVisibilityOnClassAndMethodKeepsTheMethods(): void
    {
        $response = $this->call(CacheOpposedVisibility::class, 'action');

        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function testTheVaryOfTheAttributeReachesAResponseThatAlreadyVaries(): void
    {
        $response = $this->call(CacheProbe::class, 'alreadyVaries');

        self::assertSame(
            $this->symfonyMergesTheVaryOfAnAttribute() ? ['Cookie', 'Accept-Encoding'] : ['Cookie'],
            $this->varyWithoutInertia($response),
        );
    }

    public function testAnExpressionThatCannotBeEvaluatedStopsTheRequestBeforeTheAction(): void
    {
        // symfony/expression-language is installed: the expressions are
        // evaluated with the action's arguments, and `post` is not one of them.
        // Without the package the route load fails naming it (the route loader's
        // own test).
        $response = $this->call(CacheProbe::class, 'expressions');

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(0, self::$actionCalls, 'the action never ran');
    }

    /**
     * Symfony used to drop the `vary` of a `#[Cache]` attribute whenever the
     * response already carried a Vary header, and merges it in since 7.4.26 and
     * 8.1.14 (symfony/symfony#69143). The framework wraps neither listener, so
     * the test follows the installed line.
     */
    private function symfonyMergesTheVaryOfAnAttribute(): bool
    {
        $version = (string) InstalledVersions::getVersion('symfony/http-kernel');

        return version_compare($version, '8.0', '<')
            ? version_compare($version, '7.4.26', '>=')
            : version_compare($version, '8.1.14', '>=');
    }

    /**
     * The kernel adds `Vary: X-Inertia` to every response (the Inertia listener,
     * after the cache listener); what these tests assert is the `#[Cache]` part.
     *
     * @return list<string>
     */
    private function varyWithoutInertia(Response $response): array
    {
        return array_values(array_diff($response->getVary(), ['X-Inertia']));
    }

    /**
     * @param class-string $controller
     */
    private function call(string $controller, string $action): Response
    {
        $harness = KernelHarness::create()
            ->controller($controller)
            ->route('probe', '/probe', [$controller, $action])
            ->build();

        return $harness->handleRequest(Request::create('/probe'));
    }
}

/**
 * @internal
 */
final class CacheProbe
{
    #[Cache(maxage: 3600, public: true, vary: ['Accept-Encoding'])]
    public function serverError(): Response
    {
        return new Response('', 500);
    }

    #[Cache(maxage: 3600, public: true)]
    public function fresh(): Response
    {
        return new Response('ok');
    }

    #[Cache(public: false)]
    public function private(): Response
    {
        return new Response('ok');
    }

    #[Cache(expires: '2030-01-01 00:00:00', smaxage: 60, mustRevalidate: true)]
    public function shared(): Response
    {
        return new Response('ok');
    }

    #[Cache(maxage: '120')]
    public function numericMaxAge(): Response
    {
        return new Response('ok');
    }

    #[Cache(maxage: '+1 hour')]
    public function relativeMaxAge(): Response
    {
        return new Response('ok');
    }

    #[Cache(expires: '+1 day', maxage: 3600, public: true, staleIfError: 30)]
    public function controllerWins(): Response
    {
        $response = new Response('ok');
        $response->headers->set('Cache-Control', 'private, max-age=60');
        $response->headers->set('Expires', 'Thu, 01 Jan 2032 00:00:00 GMT');

        return $response;
    }

    #[Cache(maxStale: 10, staleWhileRevalidate: '20', staleIfError: 30, noStore: true)]
    public function stale(): Response
    {
        return new Response('ok');
    }

    #[Cache(noStore: false)]
    public function noStoreFalse(): Response
    {
        $response = new Response('ok');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Cache(maxage: 60, vary: ['Accept-Encoding'])]
    public function alreadyVaries(): Response
    {
        $response = new Response('ok');
        $response->setVary(['Cookie']);

        return $response;
    }

    #[Cache(lastModified: 'post.updatedAt', etag: 'post.version')]
    public function expressions(): Response
    {
        ++CacheHeaderApplierTest::$actionCalls;

        return new Response('ok');
    }
}

/**
 * @internal
 */
#[Cache(maxage: 300)]
final class CacheClassLevel
{
    public function action(): Response
    {
        return new Response('ok');
    }
}

/**
 * @internal
 */
#[Cache(maxage: 300, vary: ['Accept-Encoding'], staleIfError: 60)]
final class CacheClassAndMethod
{
    #[Cache(maxage: 30, vary: ['Accept-Language'])]
    public function action(): Response
    {
        return new Response('ok');
    }
}

/**
 * @internal
 */
#[Cache(noStore: true)]
final class CacheClassStores
{
    #[Cache(noStore: false)]
    public function action(): Response
    {
        return new Response('ok');
    }
}

/**
 * @internal
 */
#[Cache(noStore: false)]
final class CacheClassAllows
{
    #[Cache(noStore: true)]
    public function action(): Response
    {
        return new Response('ok');
    }
}

/**
 * @internal
 */
#[Cache(public: true)]
final class CacheOpposedVisibility
{
    #[Cache(public: false)]
    public function action(): Response
    {
        return new Response('ok');
    }
}
