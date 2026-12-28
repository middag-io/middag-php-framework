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
use Middag\Framework\Http\EventListener\CorsListener;
use Middag\Framework\Tests\Http\Fixture\CorsController;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * #[Cors] sets per-route CORS headers on the actual-request response and on the
 * preflight answer, through the framework's kernel: wildcard passes through, an
 * allowlist echoes the matching origin (with Vary), a disallowed origin or
 * method gets none.
 *
 * @internal
 */
#[CoversClass(CorsListener::class)]
#[CoversClass(Cors::class)]
final class CorsHeaderApplierTest extends TestCase
{
    public function testWildcardOriginPassesThrough(): void
    {
        // Decision: a request without an Origin is not a CORS request and gets
        // no CORS header, even from a wildcard policy (as browsers and
        // NelmioCors do), so the wildcard is asserted with an Origin.
        $response = $this->actual(CorsController::class, 'open', 'https://any.example');

        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        // Allow-Methods belongs to the preflight answer, not the actual response.
        self::assertFalse($response->headers->has('Access-Control-Allow-Methods'));
        self::assertNotContains('Origin', $response->getVary());
    }

    public function testAllowlistEchoesMatchingOriginAndVaries(): void
    {
        $response = $this->actual(CorsController::class, 'restricted', 'https://app.example');

        self::assertSame('https://app.example', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
        self::assertContains('Origin', $response->getVary());
    }

    public function testDisallowedOriginGetsNoCorsHeader(): void
    {
        $response = $this->actual(CorsController::class, 'restricted', 'https://evil.example');

        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
        // The answer depends on the origin, so caches must key on it.
        self::assertContains('Origin', $response->getVary());
    }

    public function testNoOpWhenActionHasNoAttribute(): void
    {
        $response = $this->actual(CorsController::class, 'plain', 'https://app.example');

        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    }

    public function testCredentialsWithWildcardOriginIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Cors(origins: ['*'], credentials: true);
    }

    public function testActualResponseEmitsExposeHeadersButNotThePreflightHeaders(): void
    {
        // With an Origin: without one the response is not a CORS response
        // (see testWildcardOriginPassesThrough).
        $response = $this->actual(CorsExposeProbe::class, 'action', 'https://any.example');

        self::assertSame('X-Total', $response->headers->get('Access-Control-Expose-Headers'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Headers'));
        self::assertFalse($response->headers->has('Access-Control-Max-Age'));
    }

    public function testPreflightEmitsMethodsHeadersAndMaxAge(): void
    {
        $response = $this->preflight(CorsPreflightFull::class, 'https://app.example', 'POST');

        self::assertSame('https://app.example', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('GET, POST', $response->headers->get('Access-Control-Allow-Methods'));
        self::assertSame('X-Custom', $response->headers->get('Access-Control-Allow-Headers'));
        self::assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
        self::assertSame('600', $response->headers->get('Access-Control-Max-Age'));
        self::assertFalse($response->headers->has('Access-Control-Expose-Headers'));
    }

    public function testPreflightWithoutMethodsListsTheRequestedOne(): void
    {
        $response = $this->preflight(CorsPreflightBare::class, 'https://any.example', 'PATCH');

        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('PATCH', $response->headers->get('Access-Control-Allow-Methods'));
    }

    public function testPreflightForAnUnlistedMethodGetsNoCorsHeader(): void
    {
        $response = $this->preflight(CorsPreflightGetOnly::class, 'https://app.example', 'DELETE');

        // A refused preflight is still a 204, with no CORS header.
        self::assertSame(204, $response->getStatusCode());
        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Methods'));
    }

    /**
     * A controller that extends another one keeps its policy, and one of its own
     * takes the place of it.
     */
    public function testAControllerKeepsThePolicyOfItsParentClass(): void
    {
        $child = CorsPolicyOfTheParent::class;
        self::assertSame('https://app.example', $this->actual($child, 'action', 'https://app.example')->headers->get('Access-Control-Allow-Origin'));
        self::assertFalse($this->actual($child, 'action', 'https://other.example')->headers->has('Access-Control-Allow-Origin'));
        self::assertSame('https://app.example', $this->preflight($child, 'https://app.example', 'GET')->headers->get('Access-Control-Allow-Origin'));

        self::assertFalse($this->actual(CorsPolicyOfItsOwn::class, 'action', 'https://app.example')->headers->has('Access-Control-Allow-Origin'));
    }

    /**
     * With a global policy for every site, a method written again lost the one
     * that its parent class or its trait had, and was open.
     */
    public function testAMethodThatIsWrittenAgainKeepsThePolicyItHad(): void
    {
        foreach ([CorsMethodWrittenAgain::class, CorsTraitMethodWrittenAgain::class] as $controller) {
            $kernel = KernelHarness::create()
                ->controller($controller)
                ->route('probe', '/probe', [$controller, 'action'])
                ->configure(static function (ContainerBuilder $container): void {
                    $container->register(CorsListener::GLOBAL_POLICY_ID, Cors::class)->setArguments([['*']]);
                })
                ->build();

            foreach (['https://app.example' => 'https://app.example', 'https://other.example' => null] as $origin => $expected) {
                $request = Request::create('/probe', server: ['HTTP_ORIGIN' => $origin]);
                self::assertSame($expected, $kernel->handleRequest($request)->headers->get('Access-Control-Allow-Origin'), $controller);
            }
        }
    }

    /**
     * A policy that forgets the list opens the answer to nobody.
     */
    public function testAPolicyWithoutAListOfOriginsLetsNoSiteRead(): void
    {
        $actual = $this->actual(CorsPreflightNoList::class, 'action', 'https://any.example');
        self::assertSame('ok', $actual->getContent());
        self::assertFalse($actual->headers->has('Access-Control-Allow-Origin'));
        self::assertContains('Origin', $actual->getVary());

        $preflight = $this->preflight(CorsPreflightNoList::class, 'https://any.example', 'GET');
        self::assertSame(204, $preflight->getStatusCode());
        self::assertFalse($preflight->headers->has('Access-Control-Allow-Origin'));
        self::assertFalse($preflight->headers->has('Access-Control-Allow-Methods'));
    }

    /**
     * @param class-string $controller
     */
    private function actual(string $controller, string $action, ?string $origin): Response
    {
        $request = Request::create('/probe');

        if ($origin !== null) {
            $request->headers->set('Origin', $origin);
        }

        return $this->harness($controller, $action)->handleRequest($request);
    }

    /**
     * @param class-string $controller
     */
    private function preflight(string $controller, string $origin, string $method): Response
    {
        $request = Request::create('/probe', 'OPTIONS', server: [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => $method,
        ]);

        return $this->harness($controller, 'action')->handleRequest($request);
    }

    /**
     * @param class-string $controller
     */
    private function harness(string $controller, string $action): KernelHarness
    {
        return KernelHarness::create()
            ->controller($controller)
            ->route('probe', '/probe', [$controller, $action])
            ->build();
    }
}

/**
 * @internal
 */
final class CorsExposeProbe
{
    #[Cors(origins: ['*'], methods: ['GET'], headers: ['X-Custom'], exposeHeaders: ['X-Total'], maxAge: 600)]
    public function action(): Response
    {
        return new Response('ok');
    }
}

/**
 * @internal
 */
final class CorsPreflightFull
{
    #[Cors(origins: ['https://app.example'], methods: ['get', 'POST'], headers: ['X-Custom'], credentials: true, exposeHeaders: ['X-Total'], maxAge: 600)]
    public function action(): Response
    {
        return new Response('ok');
    }
}

/**
 * @internal
 */
final class CorsPreflightBare
{
    #[Cors(origins: ['*'])]
    public function action(): Response
    {
        return new Response('ok');
    }
}

/**
 * @internal
 */
final class CorsPreflightNoList
{
    #[Cors(methods: ['GET'])]
    public function action(): Response
    {
        return new Response('ok');
    }
}

/**
 * @internal
 */
final class CorsPreflightGetOnly
{
    #[Cors(origins: ['*'], methods: ['GET'])]
    public function action(): Response
    {
        return new Response('ok');
    }
}

/**
 * @internal
 */
#[Cors(origins: ['https://app.example'])]
abstract class CorsPolicyOfTheApplication
{
    public function action(): Response
    {
        return new Response('ok');
    }
}

/**
 * @internal
 */
class CorsPolicyOfTheParent extends CorsPolicyOfTheApplication
{
    public function action(): Response
    {
        return new Response('of the child');
    }
}

/**
 * @internal
 */
#[Cors]
final class CorsPolicyOfItsOwn extends CorsPolicyOfTheParent {}

/**
 * @internal
 */
class CorsPolicyOnTheMethod
{
    #[Cors(origins: ['https://app.example'])]
    public function action(): Response
    {
        return new Response('ok');
    }
}

/**
 * @internal
 */
final class CorsMethodWrittenAgain extends CorsPolicyOnTheMethod
{
    public function action(): Response
    {
        return new Response('again');
    }
}

/**
 * @internal
 */
trait CorsPolicyInATrait
{
    #[Cors(origins: ['https://app.example'])]
    public function action(): Response
    {
        return new Response('ok');
    }
}

/**
 * @internal
 */
final class CorsTraitMethodWrittenAgain
{
    use CorsPolicyInATrait;

    public function action(): Response
    {
        return new Response('again');
    }
}
