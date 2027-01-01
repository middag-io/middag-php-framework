<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Inertia;

use Closure;
use Middag\Framework\Http\EventListener\InertiaResponseListener;
use Middag\Framework\Http\Inertia\InertiaAdapter;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Framework\Tests\Http\EventListener\Support\KernelBuilder;
use Middag\Framework\Tests\Http\Inertia\Support\HostRoutedRequest;
use Middag\Ui\Envelope\Contract\ContractEnvelopeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Conformance of the server side with the Inertia protocol
 * (https://inertiajs.com/the-protocol), one row per protocol item. The page
 * object and the partial and deferred rules are the {@see InertiaResponse}'s;
 * the redirect, asset-version and `Vary` rules are the
 * {@see InertiaResponseListener}'s, run in a Symfony `HttpKernel` on the
 * dispatched request.
 *
 * Spec sections: "HTML responses", "Inertia responses", "Asset versioning",
 * "Partial reloads", "Redirects", "Deferred props", "Merging props".
 *
 * @internal
 */
#[CoversClass(InertiaResponseListener::class)]
#[CoversClass(InertiaResponse::class)]
final class InertiaProtocolConformanceTest extends TestCase
{
    protected function setUp(): void
    {
        InertiaVersionManager::setVersion('v1');
        InertiaManager::flush();
    }

    protected function tearDown(): void
    {
        InertiaManager::flush();
    }

    /** Spec "HTML responses": the first visit gets the page object in an HTML document. */
    #[Test]
    public function firstVisitIsHtmlWithThePageObject(): void
    {
        $response = $this->page('Users/Index', ['count' => 2], []);

        self::assertStringContainsString('data-page="app"', (string) $response->getContent());
        self::assertStringContainsString('"component":"Users/Index"', (string) $response->getContent());
        self::assertFalse($response->headers->has('X-Inertia'));
    }

    /** Spec "Inertia responses": JSON page object with component, props, url, version; `X-Inertia: true`; `Vary: X-Inertia`. */
    #[Test]
    public function inertiaRequestGetsJsonPageObjectWithTheProtocolHeaders(): void
    {
        $response = $this->page('Users/Index', ['count' => 2], ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v1']);
        $page = json_decode((string) $response->getContent(), true);

        self::assertSame('true', $response->headers->get('X-Inertia'));
        self::assertContains('X-Inertia', $response->getVary());
        self::assertSame('Users/Index', $page['component']);
        self::assertSame(['count' => 2], $page['props']);
        self::assertSame('/users', $page['url']);
        self::assertSame(ContractEnvelopeInterface::VERSION . '.v1', $page['version']);
    }

    /**
     * The protocol is read from the dispatched request, never from the PHP
     * globals: an `X-Inertia` header in `$_SERVER` does not make a plain request
     * an Inertia visit, and a visit on the dispatched request needs no global.
     */
    #[Test]
    public function usesTheDispatchedRequest(): void
    {
        $previous = $_SERVER;

        try {
            $_SERVER['HTTP_X_INERTIA'] = 'true';
            $plain = $this->page('Users/Index', ['count' => 2], []);

            self::assertFalse($plain->headers->has('X-Inertia'), 'a global header is not the request');
            self::assertStringContainsString('data-page="app"', (string) $plain->getContent());

            unset($_SERVER['HTTP_X_INERTIA']);
            $visit = $this->page('Users/Index', ['count' => 2], ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v1']);

            self::assertSame('true', $visit->headers->get('X-Inertia'));
        } finally {
            $_SERVER = $previous;
        }
    }

    /** Spec "Asset versioning": a GET with an outdated `X-Inertia-Version` is a 409 with `X-Inertia-Location`. */
    #[Test]
    public function staleAssetVersionOnGetIsA409WithLocation(): void
    {
        // Same contract, another build: the build part alone makes it stale.
        $response = $this->handle('GET', 200, ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v0']);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('http://localhost/users', $response->headers->get('X-Inertia-Location'));
        self::assertContains('X-Inertia', $response->getVary());
        self::assertSame('', $response->getContent());
    }

    /** Spec "Asset versioning": the version carries the page contract, so another contract with the same build is stale too. */
    #[Test]
    public function anotherContractVersionWithTheSameBuildIsA409(): void
    {
        $response = $this->handle('GET', 200, ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => 'x' . ContractEnvelopeInterface::VERSION . '.v1']);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('http://localhost/users', $response->headers->get('X-Inertia-Location'));
    }

    /** Spec "Asset versioning": on a request a host routed, the 409 reloads the URL the browser is on, not the route's path. */
    #[Test]
    public function aStaleVersionOnAHostRoutedRequestReloadsTheBrowsersUrl(): void
    {
        $builder = (new KernelBuilder())->route('users', '/users', static fn (): Response => new Response('x'));
        $listener = new InertiaResponseListener();
        $builder->dispatcher->addListener(KernelEvents::RESPONSE, $listener->upgradeRedirect(...), 20);
        $request = HostRoutedRequest::create('/users', '/admin.php?page=helpdesk&route=%2Fusers', ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => 'old']);

        $response = $builder->build()->handle($request, HttpKernelInterface::MAIN_REQUEST, true);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('http://localhost/admin.php?page=helpdesk&route=%2Fusers', $response->headers->get('X-Inertia-Location'));
    }

    /** Spec "Asset versioning": the check is for GET visits only, and only for a client that sent a version. */
    #[Test]
    public function versionCheckIsGetOnlyAndNeedsTheHeader(): void
    {
        self::assertSame(200, $this->handle('POST', 200, ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => 'old'])->getStatusCode());
        self::assertSame(200, $this->handle('GET', 200, ['HTTP_X_INERTIA' => 'true'])->getStatusCode());
        self::assertSame(200, $this->handle('GET', 200, ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v1'])->getStatusCode());
        self::assertSame(200, $this->handle('GET', 200, ['HTTP_X_INERTIA_VERSION' => 'old'])->getStatusCode(), 'not an Inertia request');
    }

    /** Spec "Asset versioning": the 409 keeps the session cookie of the original answer. */
    #[Test]
    public function theVersionConflictKeepsCookies(): void
    {
        $response = $this->handle('GET', 200, ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => 'old'], static function (): Response {
            $response = new Response('x');
            $response->headers->setCookie(Cookie::create('sid', 'abc'));

            return $response;
        });

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('abc', $response->headers->getCookies()[0]->getValue());
    }

    /** Spec "Asset versioning": a response that names its own location keeps it. */
    #[Test]
    public function anExistingLocationIsKept(): void
    {
        $response = $this->handle('GET', 409, ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => 'old'], static fn (): Response => new Response('', 409, ['X-Inertia-Location' => '/login']));

        self::assertSame('/login', $response->headers->get('X-Inertia-Location'));
    }

    /** Spec "Partial reloads": `X-Inertia-Partial-Component` and `-Data` select the props. */
    #[Test]
    public function partialReloadReturnsOnlyTheRequestedProps(): void
    {
        $response = $this->page('Users/Index', ['a' => 1, 'b' => 2, 'c' => 3], [
            'HTTP_X_INERTIA' => 'true',
            'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v1',
            'HTTP_X_INERTIA_PARTIAL_COMPONENT' => 'Users/Index',
            'HTTP_X_INERTIA_PARTIAL_DATA' => 'a,c',
        ]);

        self::assertSame(['a' => 1, 'c' => 3], json_decode((string) $response->getContent(), true)['props']);
    }

    /** Spec "Partial reloads": `X-Inertia-Partial-Except` removes props. */
    #[Test]
    public function partialExceptRemovesTheNamedProps(): void
    {
        $response = $this->page('Users/Index', ['a' => 1, 'b' => 2], [
            'HTTP_X_INERTIA' => 'true',
            'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v1',
            'HTTP_X_INERTIA_PARTIAL_COMPONENT' => 'Users/Index',
            'HTTP_X_INERTIA_PARTIAL_EXCEPT' => 'b',
        ]);

        self::assertSame(['a' => 1], json_decode((string) $response->getContent(), true)['props']);
    }

    /** Spec "Partial reloads": a partial for another component is a full visit. */
    #[Test]
    public function partialForAnotherComponentReturnsEveryProp(): void
    {
        $response = $this->page('Users/Index', ['a' => 1, 'b' => 2], [
            'HTTP_X_INERTIA' => 'true',
            'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v1',
            'HTTP_X_INERTIA_PARTIAL_COMPONENT' => 'Other/Page',
            'HTTP_X_INERTIA_PARTIAL_DATA' => 'a',
        ]);

        self::assertSame(['a' => 1, 'b' => 2], json_decode((string) $response->getContent(), true)['props']);
    }

    /** Spec "Redirects": a 302 after PUT, PATCH or DELETE is promoted to 303. */
    #[Test]
    public function redirectAfterPutPatchDeleteIs303(): void
    {
        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            $response = $this->handle($method, 302, ['HTTP_X_INERTIA' => 'true'], static fn (): Response => new RedirectResponse('/users', 302));

            self::assertSame(303, $response->getStatusCode(), $method);
            self::assertSame('/users', $response->headers->get('Location'), $method);
        }

        $moved = $this->handle('DELETE', 301, ['HTTP_X_INERTIA' => 'true'], static fn (): Response => new RedirectResponse('/users', 301));
        self::assertSame(303, $moved->getStatusCode());
    }

    /** Spec "Redirects": only the three methods are promoted; a GET redirect and a non-Inertia request are untouched. */
    #[Test]
    public function otherRedirectsAreUntouched(): void
    {
        $redirect = static fn (): Response => new RedirectResponse('/users', 302);

        self::assertSame(302, $this->handle('GET', 302, ['HTTP_X_INERTIA' => 'true'], $redirect)->getStatusCode());
        self::assertSame(302, $this->handle('POST', 302, ['HTTP_X_INERTIA' => 'true'], $redirect)->getStatusCode());
        self::assertSame(302, $this->handle('PUT', 302, [], $redirect)->getStatusCode(), 'not an Inertia request');
        self::assertSame(307, $this->handle('PUT', 307, ['HTTP_X_INERTIA' => 'true'], static fn (): Response => new RedirectResponse('/users', 307))->getStatusCode());
    }

    /** Spec "External redirects": a redirect to another site is a 409 with `X-Inertia-Location`, whatever the method and the status. */
    #[Test]
    #[DataProvider('visitsAndRedirects')]
    public function aRedirectToAnotherSiteIsAFullPageVisit(string $method, int $status): void
    {
        $response = $this->handle($method, $status, ['HTTP_X_INERTIA' => 'true'], static fn (): Response => new RedirectResponse('https://pay.example/checkout?order=7#card', $status));

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('https://pay.example/checkout?order=7#card', $response->headers->get('X-Inertia-Location'));
        self::assertFalse($response->headers->has('Location'));
        self::assertContains('X-Inertia', $response->getVary());
        self::assertSame('', $response->getContent());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function visitsAndRedirects(): iterable
    {
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            foreach ([301, 302, 303, 307, 308] as $status) {
                yield "{$method}, {$status}" => [$method, $status];
            }
        }
    }

    /** The address is read as a browser reads it. */
    #[Test]
    #[DataProvider('addressesOfAnotherSite')]
    public function anotherSiteIsAnotherSchemeHostOrPort(string $address, string $site = 'http://localhost'): void
    {
        $response = $this->redirectFrom($site, $address, ['HTTP_X_INERTIA' => 'true']);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(trim(str_replace("\t", '', $address)), $response->headers->get('X-Inertia-Location'));
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     */
    public static function addressesOfAnotherSite(): iterable
    {
        yield 'another host' => ['http://pay.example/checkout'];

        yield 'a host below this one' => ['http://pay.localhost/checkout'];

        yield 'another scheme' => ['https://localhost/users'];

        yield 'another port' => ['http://localhost:8080/users'];

        yield 'the port of the other scheme' => ['https://localhost:80/users', 'https://localhost'];

        yield 'no port, from a site that has one' => ['http://localhost/users', 'http://localhost:8080'];

        yield 'no scheme' => ['//pay.example/checkout'];

        yield 'no scheme, another port' => ['//localhost:8080/users'];

        yield 'one slash too many' => ['///pay.example/checkout'];

        yield 'backslashes' => ['\\\pay.example/checkout'];

        yield 'a slash and a backslash' => ['/\pay.example/checkout'];

        yield 'a tab between the slashes' => ["/\t/pay.example/checkout"];

        yield 'a space before' => [' //pay.example/checkout'];

        yield 'capital letters' => ['HTTPS://PAY.example/checkout'];

        yield 'this host as the name of a user' => ['http://localhost@pay.example/checkout'];

        yield 'no path' => ['http://pay.example?back=http://localhost/users'];
    }

    #[Test]
    #[DataProvider('addressesOfThisSite')]
    public function aRedirectInsideTheSiteStaysAsItWas(string $address, string $site = 'http://localhost'): void
    {
        $response = $this->redirectFrom($site, $address, ['HTTP_X_INERTIA' => 'true']);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($address, $response->headers->get('Location'));
        self::assertFalse($response->headers->has('X-Inertia-Location'));
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     */
    public static function addressesOfThisSite(): iterable
    {
        yield 'a path' => ['/users/7'];

        yield 'a relative address' => ['7/edit'];

        yield 'a query' => ['?page=2'];

        yield 'an address in the query' => ['/users?next=//pay.example/checkout'];

        yield 'the whole address' => ['http://localhost/users'];

        yield 'the port that the scheme has' => ['http://localhost:80/users'];

        yield 'the port that https has' => ['https://localhost:443/users', 'https://localhost'];

        yield 'a port of its own' => ['http://localhost:8080/users', 'http://localhost:8080'];

        yield 'no scheme' => ['//localhost/users'];

        yield 'capital letters' => ['HTTP://LocalHost/users'];

        yield 'no path' => ['http://localhost?page=2'];

        yield 'what is not a page' => ['mailto:jane@example.org'];

        yield 'code' => ['javascript:alert(1)'];

        yield 'code with a tab' => ["java\tscript:alert(1)"];
    }

    /** Outside an Inertia visit the browser follows the redirect by itself. */
    #[Test]
    public function aPlainRequestIsRedirectedToAnotherSite(): void
    {
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $response = $this->handle($method, 302, [], static fn (): Response => new RedirectResponse('https://pay.example/checkout', 302));

            self::assertSame(302, $response->getStatusCode(), $method);
            self::assertSame('https://pay.example/checkout', $response->headers->get('Location'), $method);
            self::assertFalse($response->headers->has('X-Inertia-Location'), $method);
        }
    }

    /** What was made is not a redirect, and its address may be of another site. */
    #[Test]
    public function theAddressOfWhatWasMadeStays(): void
    {
        $response = $this->handle('POST', 201, ['HTTP_X_INERTIA' => 'true'], static fn (): Response => new Response('', 201, ['Location' => 'https://files.example/7']));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('https://files.example/7', $response->headers->get('Location'));
    }

    #[Test]
    public function theFullPageVisitKeepsWhatTheRedirectCarried(): void
    {
        $redirect = static function (): Response {
            $response = new RedirectResponse('https://login.example/out', 302, ['Clear-Site-Data' => '"cache"', 'Vary' => 'Accept-Language']);
            $response->headers->setCookie(Cookie::create('sid', 'abc'));
            $response->headers->clearCookie('remember');

            return $response;
        };

        $response = $this->handle('POST', 302, ['HTTP_X_INERTIA' => 'true'], $redirect);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['sid', 'remember'], array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies()));
        self::assertSame('"cache"', $response->headers->get('Clear-Site-Data'));
        self::assertSame(['Accept-Language', 'X-Inertia'], $response->getVary());
    }

    /** The action already ran, so a page of an older build does not make it run again. */
    #[Test]
    public function anOlderPageGoesStraightToTheOtherSite(): void
    {
        $response = $this->handle('GET', 302, ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => 'old'], static fn (): Response => new RedirectResponse('https://pay.example/checkout'));

        self::assertSame('https://pay.example/checkout', $response->headers->get('X-Inertia-Location'));
    }

    /** Spec "Inertia responses" (caching): every response varies on `X-Inertia`, existing entries kept. */
    #[Test]
    public function everyResponseVariesOnInertiaAndKeepsItsOwnVary(): void
    {
        $plain = $this->handle('GET', 200, []);
        $own = $this->handle('GET', 200, [], static fn (): Response => new Response('x', 200, ['Vary' => 'Accept-Encoding']));

        self::assertContains('X-Inertia', $plain->getVary());
        self::assertSame(['Accept-Encoding', 'X-Inertia'], $own->getVary());
    }

    /** Spec "Inertia responses" (caching): the listener adds the entry once. */
    #[Test]
    public function theVaryEntryIsNotDuplicated(): void
    {
        $response = $this->handle('GET', 200, ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v1'], static fn (): Response => new Response('x', 200, ['Vary' => 'X-Inertia']));

        self::assertSame(['X-Inertia'], $response->getVary());
    }

    /** Spec "Deferred props": deferred props are left out and announced under `deferredProps` by group. */
    #[Test]
    public function deferredPropsAreAnnouncedByGroup(): void
    {
        $response = $this->page('Users/Index', [
            'users' => [1],
            'stats' => InertiaAdapter::defer(static fn (): array => [9], 'metrics'),
        ], ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v1']);
        $page = json_decode((string) $response->getContent(), true);

        self::assertSame(['users' => [1]], $page['props']);
        self::assertSame(['metrics' => ['stats']], $page['deferredProps']);
    }

    /** Spec "Merging props": merge props are announced under `mergeProps`. */
    #[Test]
    public function mergePropsAreAnnounced(): void
    {
        $response = $this->page('Users/Index', [
            'feed' => InertiaAdapter::merge([1, 2]),
        ], ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => ContractEnvelopeInterface::VERSION . '.v1']);
        $page = json_decode((string) $response->getContent(), true);

        self::assertSame([1, 2], $page['props']['feed']);
        self::assertSame(['feed'], $page['mergeProps']);
    }

    /**
     * @param array<string, mixed>  $props
     * @param array<string, string> $server
     */
    private function page(string $component, array $props, array $server): Response
    {
        $request = Request::create('/users', 'GET', server: $server);

        return (new InertiaResponse($component, $props, $request))->toResponse();
    }

    /**
     * @param array<string, string> $server
     */
    private function redirectFrom(string $site, string $address, array $server): Response
    {
        $builder = (new KernelBuilder())->route('users', '/users', static function () use ($address): Response {
            $response = new Response('', 302);
            $response->headers->set('Location', $address);

            return $response;
        });
        $builder->dispatcher->addListener(KernelEvents::RESPONSE, (new InertiaResponseListener())->upgradeRedirect(...), 20);

        return $builder->build()->handle(Request::create($site . '/users', 'POST', server: $server), HttpKernelInterface::MAIN_REQUEST, true);
    }

    /**
     * Runs the request through a Symfony kernel with the Inertia listener.
     *
     * @param array<string, string> $server
     */
    private function handle(string $method, int $status, array $server, ?Closure $action = null): Response
    {
        $action ??= static fn (): Response => new Response('x', $status);

        $builder = (new KernelBuilder())->route('users', '/users', $action);
        $listener = new InertiaResponseListener();
        $builder->dispatcher->addListener(KernelEvents::RESPONSE, $listener->upgradeRedirect(...), 20);
        $builder->dispatcher->addListener(KernelEvents::RESPONSE, $listener->addVary(...), -20);

        return $builder->build()->handle(Request::create('/users', $method, server: $server), HttpKernelInterface::MAIN_REQUEST, true);
    }
}
