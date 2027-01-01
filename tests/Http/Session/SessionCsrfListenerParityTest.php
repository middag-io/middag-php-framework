<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use Closure;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\XsrfCookieListener;
use Middag\Framework\Http\Security\Conformance\CsrfTokenVerifierConformanceTestCase;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Security\SymfonyCsrfTokenVerifier;
use Middag\Framework\Http\Session\RequestSessionListener;
use Middag\Framework\Http\Session\SaveSessionListener;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Kernel\Container\KernelPasses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * FW-021, FW-001: session and CSRF run as listeners and pass the same security
 * cases as the verifier port, and the standalone composition keeps session,
 * CSRF, flash and the fail-closed login with no PSR-15 pipeline.
 *
 * The cases are the ones of the verifier conformance kit
 * ({@see CsrfTokenVerifierConformanceTestCase}):
 * safe method without a token, missing token, valid token, divergent origin,
 * token id. Each one is driven as an HTTP request through Symfony's
 * `HttpKernel` with the real listeners and the real
 * {@see SymfonyCsrfTokenVerifier}, and the outcome of the listeners must equal
 * the answer of the port for the same request.
 *
 * @internal
 */
final class SessionCsrfListenerParityTest extends TestCase
{
    private const string ORIGIN = 'https://app.example.test';

    private ContainerBuilder $container;

    private HttpKernelInterface $kernel;

    /** @var list<string> */
    private array $ran = [];

    protected function setUp(): void
    {
        InertiaManager::flush();
        $this->ran = [];
        $this->kernel = $this->standalone();
    }

    protected function tearDown(): void
    {
        InertiaManager::flush();
    }

    #[Test]
    #[DataProvider('provideKitCases')]
    public function theListenersAnswerLikeTheVerifierPortForTheSameRequest(string $case, string $method, string $mutation, bool $valid): void
    {
        $request = $this->build($method, $mutation);

        $port = $this->verifier()->isRequestValid($this->build($method, $mutation), Csrf::DEFAULT_ID);
        $response = $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);

        self::assertSame($valid, $port, 'the port answers as the conformance kit expects (' . $case . ')');

        if ($port) {
            self::assertLessThan(300, $response->getStatusCode(), 'the listeners let through what the port accepts');
            self::assertNotSame([], $this->ran, 'the action ran');

            return;
        }

        self::assertSame(403, $response->getStatusCode(), 'the listeners refuse what the port refuses');
        self::assertSame('csrf_token_mismatch', json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['error']);
        self::assertSame([], $this->ran, 'the action never ran');
    }

    /**
     * @return iterable<string, array{string, string, string, bool}> case, method, mutation, valid
     */
    public static function provideKitCases(): iterable
    {
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            yield 'a safe method is valid without a token: ' . $method => ['safe', $method, 'none', true];
        }

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            yield 'a missing token is refused: ' . $method => ['missing', $method, 'none', false];

            yield 'a valid token in the header is accepted: ' . $method => ['valid', $method, 'header', true];

            yield 'a valid token in the xsrf header is accepted: ' . $method => ['valid', $method, 'xsrf', true];

            yield 'a valid token in the body field is accepted: ' . $method => ['valid', $method, 'field', true];

            yield 'a divergent Origin is refused even with a valid token: ' . $method => ['origin', $method, 'origin', false];

            yield 'a cross-site Sec-Fetch-Site is refused even with a valid token: ' . $method => ['origin', $method, 'fetch-site', false];

            yield 'a token of another id is refused: ' . $method => ['id', $method, 'other-id', false];

            yield 'a garbage token is refused: ' . $method => ['garbage', $method, 'garbage', false];
        }
    }

    #[Test]
    public function theTokenTheListenersHandOutIsAStringThePortAccepts(): void
    {
        $response = $this->kernel->handle($this->request('GET', ['Accept' => 'text/html']), HttpKernelInterface::MAIN_REQUEST, true);
        $cookie = $this->xsrfCookie($response);

        self::assertNotNull($cookie);
        self::assertNotSame('', $cookie->getValue());

        $post = $this->request('POST', ['X-XSRF-TOKEN' => (string) $cookie->getValue()]);

        self::assertSame(200, $this->kernel->handle($post, HttpKernelInterface::MAIN_REQUEST, true)->getStatusCode());
        self::assertTrue($this->verifier()->isRequestValid($this->signedBy($cookie), Csrf::DEFAULT_ID), 'the port accepts the token of the cookie too');
    }

    #[Test]
    public function sessionAndCsrfAreListenersOfSymfonyHttpKernelAndNoPsr15PipelineIsInvolved(): void
    {
        self::assertInstanceOf(HttpKernel::class, $this->kernel);

        $listeners = [];

        foreach ($this->container->getDefinitions() as $id => $definition) {
            if ($definition->hasTag('kernel.event_listener')) {
                $listeners[$definition->getClass()] = $id;
            }
        }

        foreach ([RequestSessionListener::class, SaveSessionListener::class, CsrfTokenShareListener::class, XsrfCookieListener::class] as $class) {
            self::assertArrayHasKey($class, $listeners, $class . ' is a kernel listener');
        }

        foreach ($this->container->getDefinitions() as $id => $definition) {
            $class = $definition->getClass();

            if (null === $class || !class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            self::assertFalse($reflection->implementsInterface(MiddlewareInterface::class), $id . ' is a PSR-15 middleware');
            self::assertFalse($reflection->implementsInterface(RequestHandlerInterface::class), $id . ' is a PSR-15 handler');
        }

        $request = $this->request('GET');
        self::assertFalse($request->hasSession(), 'nothing started a session before the kernel');

        $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);

        self::assertTrue($request->hasSession(), 'the request listener bound the session');
        self::assertSame($this->container->get(SessionInterface::class), $request->getSession());
        self::assertNotSame('', $request->getSession()->getId(), 'the session was started by the listeners');
    }

    #[Test]
    public function aFlashMessageSurvivesOneRedirectThroughTheListeners(): void
    {
        $token = $this->xsrfToken($this->kernel->handle($this->request('GET'), HttpKernelInterface::MAIN_REQUEST, true));

        $redirect = $this->kernel->handle($this->request('POST', ['X-XSRF-TOKEN' => $token], '/flash'), HttpKernelInterface::MAIN_REQUEST, true);

        self::assertSame(303, $redirect->getStatusCode());
        self::assertSame('/inbox', $redirect->headers->get('Location'));

        InertiaManager::flush();
        $this->kernel->handle($this->withSessionCookie($this->request('GET', [], '/inbox')), HttpKernelInterface::MAIN_REQUEST, true);

        $flash = InertiaManager::getShared()['flash'] ?? null;
        self::assertInstanceOf(Closure::class, $flash, 'the flash listener shares the flash on the next request');
        self::assertStringContainsString('Saved', json_encode($flash(), \JSON_THROW_ON_ERROR), 'the message crossed the redirect');

        InertiaManager::flush();
        $this->kernel->handle($this->withSessionCookie($this->request('GET', [], '/inbox')), HttpKernelInterface::MAIN_REQUEST, true);

        self::assertStringNotContainsString('Saved', json_encode(InertiaManager::getShared()['flash'](), \JSON_THROW_ON_ERROR), 'a flash lives for one request only');
    }

    #[Test]
    public function aProtectedRouteWithoutLoginFailsClosed(): void
    {
        $browser = $this->kernel->handle($this->request('GET', ['Accept' => 'text/html'], '/dashboard'), HttpKernelInterface::MAIN_REQUEST, true);
        $api = $this->kernel->handle($this->request('GET', ['Accept' => 'application/json'], '/dashboard'), HttpKernelInterface::MAIN_REQUEST, true);

        self::assertSame(303, $browser->getStatusCode());
        self::assertSame(401, $api->getStatusCode());
        self::assertSame([], $this->ran, 'the action never ran');
        self::assertFalse($this->container->get(AuthenticatorInterface::class)->check());
    }

    private function verifier(): CsrfTokenVerifierInterface
    {
        $verifier = $this->container->get(CsrfTokenVerifierInterface::class);

        self::assertInstanceOf(SymfonyCsrfTokenVerifier::class, $verifier, 'the real verifier, never a stub');

        return $verifier;
    }

    /**
     * A request for the given case. The token is made by the verifier port over
     * the one session of the composition, the way the page gets it.
     */
    private function build(string $method, string $mutation): Request
    {
        $request = $this->request($method);
        $session = $this->container->get(SessionInterface::class);
        $request->setSession($session);

        $token = $this->verifier()->getToken($request, Csrf::DEFAULT_ID);

        switch ($mutation) {
            case 'header':
                $request->headers->set('X-CSRF-Token', $token);

                break;

            case 'xsrf':
                $request->headers->set('X-XSRF-TOKEN', $token);

                break;

            case 'field':
                $request = Request::create(self::ORIGIN . '/resource', $method, ['_token' => $token]);
                $request->headers->set('Accept', 'application/json');

                break;

            case 'origin':
                $request->headers->set('X-CSRF-Token', $token);
                $request->headers->set('Origin', 'https://evil.example.test');

                break;

            case 'fetch-site':
                $request->headers->set('X-CSRF-Token', $token);
                $request->headers->set('Sec-Fetch-Site', 'cross-site');

                break;

            case 'other-id':
                $request->headers->set('X-CSRF-Token', $this->verifier()->getToken($request, 'another_id'));

                break;

            case 'garbage':
                $request->headers->set('X-CSRF-Token', 'not-a-token');

                break;
        }

        // The request listener binds the session itself; the port needs it
        // before, so the clone given to the kernel starts without one.
        return $this->withoutSession($request);
    }

    private function withoutSession(Request $request): Request
    {
        $fresh = Request::create(self::ORIGIN . '/resource', $request->getMethod(), $request->request->all());
        $fresh->headers->replace($request->headers->all());

        return $this->withSessionCookie($fresh);
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $method, array $headers = [], string $path = '/resource'): Request
    {
        $request = $this->withSessionCookie(Request::create(self::ORIGIN . $path, $method));
        $request->headers->set('Accept', 'application/json');

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }

    private function signedBy(Cookie $cookie): Request
    {
        $request = $this->request('POST', ['X-XSRF-TOKEN' => (string) $cookie->getValue()]);
        $request->setSession($this->container->get(SessionInterface::class));

        return $request;
    }

    /** A visitor that already has a session. */
    private function withSessionCookie(Request $request): Request
    {
        $session = $this->container->get(SessionInterface::class);
        $request->cookies->set($session->getName(), '' === $session->getId() ? 'known' : $session->getId());

        return $request;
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

    /**
     * The standalone composition as a component builds it: a container, the
     * kernel services, the standalone session and Symfony's `HttpKernel`.
     */
    private function standalone(): HttpKernelInterface
    {
        $routes = new RouteCollection();
        $any = ['GET', 'HEAD', 'OPTIONS', 'POST', 'PUT', 'PATCH', 'DELETE'];

        $routes->add('resource', new Route('/resource', ['_controller' => #[Auth(login: false)] fn (): Response => $this->action('resource')], [], [], '', [], $any));
        $routes->add('flash', new Route('/flash', ['_controller' => #[Auth(login: false)] function (): Response {
            $this->container->get(SessionInterface::class)->getFlashBag()->add('success', 'Saved');

            return new Response('', 303, ['Location' => '/inbox']);
        }], [], [], '', [], ['POST']));
        $routes->add('inbox', new Route('/inbox', ['_controller' => #[Auth(login: false)] fn (): Response => $this->action('inbox')], [], [], '', [], ['GET']));
        $routes->add('dashboard', new Route('/dashboard', ['_controller' => fn (): Response => $this->action('dashboard')], [], [], '', [], ['GET']));

        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);

        foreach ([RouteCollection::class => $routes, RequestContext::class => new RequestContext()] as $id => $instance) {
            $container->register($id, $instance::class)->setSynthetic(true)->setPublic(true);
        }

        HttpKernelFactory::register($container);
        HttpKernelFactory::registerSession($container, SessionTarget::Standalone, ['mock_storage' => true]);

        $container->register(SessionAuthenticator::class, SessionAuthenticator::class)
            ->setArguments([new Reference(SessionInterface::class), new Reference(ClearableTokenStorageInterface::class)])
            ->setPublic(true);
        $container->setAlias(AuthenticatorInterface::class, SessionAuthenticator::class)->setPublic(true);

        $container->getAlias(SessionInterface::class)->setPublic(true);
        $container->getAlias(CsrfTokenVerifierInterface::class)->setPublic(true);

        KernelPasses::register($container);
        $container->compile();

        $container->set(RouteCollection::class, $routes);
        $container->set(RequestContext::class, new RequestContext());

        $this->container = $container;

        $kernel = $container->get(HttpKernelInterface::class);
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);

        return $kernel;
    }

    private function action(string $name): Response
    {
        $this->ran[] = $name;

        return new Response($name);
    }
}
