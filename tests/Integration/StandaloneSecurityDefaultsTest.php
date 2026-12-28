<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Integration;

use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Auth\SessionCapabilityChecker;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Tests\Http\Fixture\RoutedGuardedController;
use Middag\Framework\Tests\Http\Support\ArrayCapabilitySource;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * The standalone composition, built the way a component builds it (a container,
 * the kernel services, the session of the standalone target, the session
 * authenticator and capability checker, Symfony's `HttpKernel`), keeps the
 * security defaults end to end: login by default, a failing boot for a missing
 * port, CSRF on every unsafe request of a session, a masked token cookie, a
 * rotated session at login and logout, and no detail in a server error.
 *
 * The cases that need a real web SAPI (the flags of the session cookie) live in
 * `SymfonySessionIntegrationTest`; the table of the guarantees and the test that
 * proves each is in the "Security defaults" section of API-STABILITY.md.
 *
 * @internal
 */
final class StandaloneSecurityDefaultsTest extends TestCase
{
    private const string ORIGIN = 'https://app.example.test';

    private ContainerBuilder $container;

    /** @var list<string> */
    private array $ran = [];

    protected function setUp(): void
    {
        InertiaManager::flush();
    }

    protected function tearDown(): void
    {
        InertiaManager::flush();
    }

    #[Test]
    public function anAnonymousCallerNeedsToLoginOnARouteThatDeclaresNothing(): void
    {
        $kernel = $this->standalone();

        $browser = $this->send($kernel, 'GET', '/dashboard');
        $api = $this->send($kernel, 'GET', '/dashboard', ['Accept' => 'application/json']);

        self::assertSame(303, $browser->getStatusCode());
        self::assertSame(401, $api->getStatusCode());
        self::assertSame([], $this->ran, 'the action never ran');
    }

    #[Test]
    public function aRouteThatDeclaresItselfPublicIsOpenToAnAnonymousCaller(): void
    {
        $response = $this->send($this->standalone(), 'GET', '/login');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['login-form'], $this->ran);
    }

    #[Test]
    public function aCapabilityDeclarationIsGrantedOrRefusedAndAnAnonymousCallerIsNeverToldAboutIt(): void
    {
        $kernel = $this->standalone();

        self::assertSame(401, $this->send($kernel, 'GET', '/reports', ['Accept' => 'application/json'])->getStatusCode(), 'login is decided before the capability');

        $this->logIn($kernel);

        self::assertSame(200, $this->send($kernel, 'GET', '/reports')->getStatusCode(), 'the source gives the capability');

        $refused = $this->send($kernel, 'GET', '/admin', ['Accept' => 'application/json']);
        self::assertSame(403, $refused->getStatusCode());
        self::assertSame('forbidden', json_decode((string) $refused->getContent(), true, 512, \JSON_THROW_ON_ERROR)['error']);
    }

    #[Test]
    public function aCapabilityDeclarationWithoutACheckerDoesNotBoot(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('CapabilityCheckerInterface');

        $this->standalone(withChecker: false, controller: RoutedGuardedController::class);
    }

    #[Test]
    public function anAuthenticatedPostWithoutATokenIsRefusedAndTheActionDoesNotRun(): void
    {
        $kernel = $this->standalone();
        $this->logIn($kernel);
        $this->ran = [];

        $response = $this->send($kernel, 'POST', '/write', ['Accept' => 'application/json']);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('csrf_token_mismatch', json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['error']);
        self::assertSame([], $this->ran);
    }

    #[Test]
    public function anAuthenticatedPostWithTheTokenOfTheCookieIsAcceptedUnlessItComesFromAnotherSite(): void
    {
        $kernel = $this->standalone();
        $this->logIn($kernel);
        $token = $this->xsrfToken($this->send($kernel, 'GET', '/dashboard'));

        self::assertSame(200, $this->send($kernel, 'POST', '/write', ['X-XSRF-TOKEN' => $token, 'Accept' => 'application/json'])->getStatusCode());
        self::assertSame(403, $this->send($kernel, 'POST', '/write', ['X-XSRF-TOKEN' => $token, 'Origin' => 'https://evil.example.test', 'Accept' => 'application/json'])->getStatusCode());
        self::assertSame(['dashboard', 'write'], array_slice($this->ran, -2));
    }

    #[Test]
    public function aPublicRoutePostStillNeedsAToken(): void
    {
        $response = $this->send($this->standalone(), 'POST', '/login', ['Accept' => 'application/json']);

        self::assertSame(403, $response->getStatusCode(), 'an anonymous session is a session: login CSRF is closed');
    }

    #[Test]
    public function theTokenCookieIsMaskedNewOnEveryResponseAndSecureOnlyOverHttps(): void
    {
        $kernel = $this->standalone();

        $first = $this->send($kernel, 'GET', '/login');
        $second = $this->send($kernel, 'GET', '/login');
        $plain = $this->send($kernel, 'GET', '/login', [], 'http://app.example.test');

        $cookie = $this->xsrfCookie($first);
        self::assertNotNull($cookie);
        self::assertTrue($cookie->isSecure());
        self::assertFalse($cookie->isHttpOnly(), 'the script of the page reads it to echo it');
        self::assertSame('lax', $cookie->getSameSite());
        self::assertNotSame($cookie->getValue(), $this->xsrfToken($second), 'a new masked value on each response');
        self::assertNotNull($this->xsrfCookie($plain));
        self::assertFalse($this->xsrfCookie($plain)->isSecure());

        $stored = $this->container->get(ClearableTokenStorageInterface::class)->getToken('middag');
        self::assertNotSame($stored, $cookie->getValue(), 'the cookie never carries the stored token');
        self::assertSame(200, $this->send($kernel, 'POST', '/hook', ['X-XSRF-TOKEN' => $cookie->getValue()])->getStatusCode(), 'the masked value of the cookie validates');
    }

    #[Test]
    public function loginRotatesTheSessionAndTheTokenAndLogoutInvalidatesBoth(): void
    {
        $kernel = $this->standalone();
        $session = $this->container->get(SessionInterface::class);
        $beforeToken = $this->xsrfToken($this->send($kernel, 'GET', '/login'));
        $beforeId = $session->getId();
        self::assertNotSame('', $beforeId);

        $this->send($kernel, 'POST', '/login', ['X-XSRF-TOKEN' => $beforeToken]);

        self::assertNotSame($beforeId, $session->getId(), 'the session id changes at login');
        self::assertSame(7, $this->container->get(AuthenticatorInterface::class)->id());
        self::assertSame(403, $this->send($kernel, 'POST', '/write', ['X-XSRF-TOKEN' => $beforeToken, 'Accept' => 'application/json'])->getStatusCode(), 'the token read before the login does not validate after it');

        $token = $this->xsrfToken($this->send($kernel, 'GET', '/dashboard'));
        $loggedInId = $session->getId();
        $session->set('cart', ['a']);

        $this->send($kernel, 'POST', '/logout', ['X-XSRF-TOKEN' => $token]);

        self::assertNotSame($loggedInId, $session->getId(), 'the session id changes at logout');
        self::assertNull($session->get('cart'), 'the data of the session is gone');
        self::assertFalse($this->container->get(AuthenticatorInterface::class)->check());
        self::assertSame(401, $this->send($kernel, 'GET', '/dashboard', ['Accept' => 'application/json'])->getStatusCode());

        $stale = Request::create(self::ORIGIN . '/write', 'POST');
        $stale->setSession($session);
        $stale->headers->set('X-XSRF-TOKEN', $token);
        self::assertFalse($this->container->get(CsrfTokenVerifierInterface::class)->isRequestValid($stale, 'middag'), 'the token of the closed session does not validate');
    }

    #[Test]
    public function aServerErrorShowsNoDetailOutsideDebug(): void
    {
        $kernel = $this->standalone();

        $json = $this->send($kernel, 'GET', '/boom', ['Accept' => 'application/json']);
        $html = $this->send($kernel, 'GET', '/boom');

        foreach ([$json, $html] as $response) {
            self::assertSame(500, $response->getStatusCode());
            self::assertStringNotContainsString('hunter2', (string) $response->getContent());
            self::assertStringNotContainsString('RuntimeException', (string) $response->getContent());
            self::assertStringNotContainsString('StandaloneSecurityDefaultsTest', (string) $response->getContent(), 'no file or trace');
        }
    }

    /**
     * Builds the standalone as a component does, with no framework kernel class
     * of its own.
     */
    private function standalone(bool $withChecker = true, ?string $controller = null): HttpKernelInterface
    {
        $routes = new RouteCollection();
        $this->routes($routes);

        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);

        $routesInstance = $routes;
        $context = new RequestContext();

        foreach ([RouteCollection::class => $routesInstance, RequestContext::class => $context] as $id => $instance) {
            $container->register($id, $instance::class)->setSynthetic(true)->setPublic(true);
        }

        HttpKernelFactory::register($container);
        HttpKernelFactory::registerSession($container, SessionTarget::Standalone, ['mock_storage' => true]);

        $container->register(SessionAuthenticator::class, SessionAuthenticator::class)
            ->setArguments([new Reference(SessionInterface::class), new Reference(ClearableTokenStorageInterface::class)])
            ->setPublic(true);
        $container->setAlias(AuthenticatorInterface::class, SessionAuthenticator::class)->setPublic(true);

        if ($withChecker) {
            $container->register(SessionCapabilityChecker::class, SessionCapabilityChecker::class)
                ->setArguments([new Reference(AuthenticatorInterface::class), new Definition(ArrayCapabilitySource::class, [[7 => ['reports.view']]])])
                ->setPublic(true);
            $container->setAlias(CapabilityCheckerInterface::class, SessionCapabilityChecker::class)->setPublic(true);
        }

        if (null !== $controller) {
            $container->register($controller, $controller)->addTag('controller.service_arguments');
        }

        $container->getAlias(ClearableTokenStorageInterface::class)->setPublic(true);
        $container->getAlias(SessionInterface::class)->setPublic(true);
        $container->getAlias(CsrfTokenVerifierInterface::class)->setPublic(true);

        KernelPasses::register($container);
        $container->compile();

        $container->set(RouteCollection::class, $routesInstance);
        $container->set(RequestContext::class, $context);

        $this->container = $container;

        $kernel = $container->get(HttpKernelInterface::class);
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);

        return $kernel;
    }

    private function routes(RouteCollection $routes): void
    {
        $add = function (string $name, string $path, callable $controller, string $method) use ($routes): void {
            $routes->add($name, new Route($path, ['_controller' => $controller], [], [], '', [], [$method]));
        };

        $add('login_form', '/login', #[Auth(login: false)] fn (): Response => $this->action('login-form'), 'GET');
        $add('login', '/login', #[Auth(login: false)] function (): Response {
            $this->container->get(AuthenticatorInterface::class)->login(7);

            return new Response('', 303, ['Location' => '/dashboard']);
        }, 'POST');
        $add('logout', '/logout', function (): Response {
            $this->container->get(AuthenticatorInterface::class)->logout();

            return new Response('', 303, ['Location' => '/login']);
        }, 'POST');
        $add('dashboard', '/dashboard', fn (): Response => $this->action('dashboard'), 'GET');
        $add('reports', '/reports', #[Auth(capabilities: ['reports.view'])] fn (): Response => $this->action('reports'), 'GET');
        $add('admin', '/admin', #[Auth(capabilities: ['admin.all'])] fn (): Response => $this->action('admin'), 'GET');
        $add('write', '/write', fn (): Response => $this->action('write'), 'POST');
        $add('hook', '/hook', #[Auth(login: false)] fn (): Response => $this->action('hook'), 'POST');
        $add('boom', '/boom', #[Auth(login: false)] static function (): never {
            throw new RuntimeException('connect failed: password=hunter2');
        }, 'GET');
    }

    private function action(string $name): Response
    {
        $this->ran[] = $name;

        return new Response($name);
    }

    /**
     * Logs in the way a browser does: read the form (which hands out the
     * token), post the login with it.
     */
    private function logIn(HttpKernelInterface $kernel): void
    {
        $token = $this->xsrfToken($this->send($kernel, 'GET', '/login'));
        $this->send($kernel, 'POST', '/login', ['X-XSRF-TOKEN' => $token]);
        self::assertTrue($this->container->get(AuthenticatorInterface::class)->check());
    }

    /**
     * @param array<string, string> $headers
     */
    private function send(HttpKernelInterface $kernel, string $method, string $path, array $headers = [], string $origin = self::ORIGIN): Response
    {
        $request = Request::create($origin . $path, $method);
        // A visitor that already has a session.
        $session = $this->container->get(SessionInterface::class);
        $request->cookies->set($session->getName(), '' === $session->getId() ? 'known' : $session->getId());

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
    }

    private function xsrfToken(Response $response): string
    {
        $cookie = $this->xsrfCookie($response);
        self::assertNotNull($cookie, 'the response hands out the XSRF-TOKEN cookie');

        return (string) $cookie->getValue();
    }

    private function xsrfCookie(Response $response): ?Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ('XSRF-TOKEN' === $cookie->getName()) {
                return $cookie;
            }
        }

        return null;
    }
}
