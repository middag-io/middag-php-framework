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

use InvalidArgumentException;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `SessionAuthenticator::class` as the authenticator option: the composition
 * registers it as a service wired with its own session and CSRF token storage,
 * so a component logs in through it with no extra wiring.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
final class StandaloneSessionAuthenticatorTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/SessionAuthApp';

    /**
     * The cookies the responses set, sent back on the next request as a
     * browser does: the authenticator reads no session a request does not name.
     *
     * @var array<string, string>
     */
    private array $jar = [];

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        // create() reports the environment as the host hint; leave none behind.
        Environment::reset();
    }

    #[Test]
    public function aProtectedRouteIs401WithoutALogin(): void
    {
        $response = $this->send($this->app(), Request::create('/me', server: ['HTTP_ACCEPT' => 'application/json']));

        self::assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function aLoginThroughTheCompositionsSessionOpensAProtectedRoute(): void
    {
        $app = $this->app();
        $this->visit($app);

        $login = $this->post($app, '/login');
        self::assertSame(200, $login->getStatusCode(), (string) $login->getContent());
        $body = json_decode((string) $login->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(7, $body['id']);
        self::assertSame('', $body['before'], 'a visitor who signs in had no session');
        self::assertNotSame('', $body['after']);

        $me = $this->send($app, $this->request('GET', '/me'));
        self::assertSame(200, $me->getStatusCode(), (string) $me->getContent());
        self::assertSame(['id' => 7], json_decode((string) $me->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aLoginRotatesTheCsrfToken(): void
    {
        $app = $this->app();
        $this->visit($app);
        $token = $this->cookie($this->post($app, '/login'), 'XSRF-TOKEN');
        self::assertNotNull($token, 'the first session of the visitor comes with its token');

        $login = $this->post($app, '/login', $token);
        self::assertSame(200, $login->getStatusCode(), (string) $login->getContent());
        $body = json_decode((string) $login->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertNotSame($body['before'], $body['after'], 'the login migrates the session');

        $stale = $this->post($app, '/login', $token);
        self::assertSame(403, $stale->getStatusCode(), 'a token read before the login does not validate after it');

        $fresh = $this->cookie($login, 'XSRF-TOKEN');
        self::assertNotNull($fresh, 'the login response carries a new token');
        self::assertNotSame($token, $fresh);
        self::assertSame(200, $this->post($app, '/login', $fresh)->getStatusCode());
    }

    /**
     * @param array<string, string> $headers
     */
    #[Test]
    #[DataProvider('origins')]
    public function aFormOfAPublicPageIsProtectedByTheOriginOfTheRequest(array $headers, int $status): void
    {
        $request = $this->request('POST', '/login');
        $request->headers->add($headers);

        $response = $this->send($this->app(), $request);

        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame($status === 200, $response->headers->getCookies() !== [], 'the session begins with the login, and not before');
    }

    /**
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function origins(): iterable
    {
        yield 'the page of the application' => [['Origin' => 'http://localhost'], 200];

        yield 'an older browser, with only the address of the page' => [['Referer' => 'http://localhost/login'], 200];

        yield 'the browser says that it is the same origin' => [['Sec-Fetch-Site' => 'same-origin'], 200];

        yield 'another site' => [['Origin' => 'https://other.example.org'], 403];

        yield 'a sibling address' => [['Sec-Fetch-Site' => 'same-site'], 403];

        yield 'nothing says where it came from' => [[], 403];
    }

    #[Test]
    public function aVisitorThatHasASessionStillNeedsTheToken(): void
    {
        $app = $this->app();
        $this->post($app, '/login');

        self::assertSame(403, $this->post($app, '/login')->getStatusCode(), 'the origin alone is not enough here');
    }

    #[Test]
    public function aClassThatIsNotAnAuthenticatorIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"authenticator"');

        // @phpstan-ignore argument.type (the refusal of a wrong class-string is the point)
        StandaloneApp::create(projectDir: self::APP, debug: true, authenticator: self::class, accessDefault: AccessDefault::RequireLogin, environment: 'test');
    }

    #[Test]
    public function anInterfaceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        StandaloneApp::create(projectDir: self::APP, debug: true, authenticator: AuthenticatorInterface::class, accessDefault: AccessDefault::RequireLogin, environment: 'test');
    }

    private function app(): StandaloneApp
    {
        return StandaloneApp::create(
            projectDir: self::APP,
            debug: true,
            authenticator: SessionAuthenticator::class,
            accessDefault: AccessDefault::RequireLogin,
            environment: 'test',
            logger: new NullLogger(),
        );
    }

    /**
     * A first visit to a public page, which opens no session.
     */
    private function visit(StandaloneApp $app): void
    {
        $page = $this->send($app, $this->request('GET', '/'));

        self::assertSame(200, $page->getStatusCode());
        self::assertSame([], $page->headers->getCookies(), 'the page keeps nothing about who reads it');
    }

    private function post(StandaloneApp $app, string $path, string $token = ''): Response
    {
        $request = $this->request('POST', $path);
        $request->headers->set('Sec-Fetch-Site', 'same-origin');
        $request->headers->set('X-XSRF-TOKEN', $token);

        return $this->send($app, $request);
    }

    private function request(string $method, string $path): Request
    {
        return Request::create($path, $method, cookies: $this->jar, server: ['HTTP_ACCEPT' => 'application/json']);
    }

    private function send(StandaloneApp $app, Request $request): Response
    {
        $response = $app->handle($request);

        foreach ($response->headers->getCookies() as $cookie) {
            $this->jar[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $response;
    }

    private function cookie(Response $response, string $name): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie instanceof Cookie && $cookie->getName() === $name) {
                return (string) $cookie->getValue();
            }
        }

        return null;
    }
}
