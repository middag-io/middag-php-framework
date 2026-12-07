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
        $response = $this->app()->handle(Request::create('/me', server: ['HTTP_ACCEPT' => 'application/json']));

        self::assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function aLoginThroughTheCompositionsSessionOpensAProtectedRoute(): void
    {
        $app = $this->app();
        $token = $this->visit($app);

        $login = $this->post($app, '/login', $token);
        self::assertSame(200, $login->getStatusCode(), (string) $login->getContent());
        $body = json_decode((string) $login->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(7, $body['id']);
        self::assertNotSame('', $body['before'], 'the login ran on the started session of the request');
        self::assertNotSame($body['before'], $body['after'], 'the login migrates the session');

        $me = $app->handle($this->request('GET', '/me'));
        self::assertSame(200, $me->getStatusCode(), (string) $me->getContent());
        self::assertSame(['id' => 7], json_decode((string) $me->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aLoginRotatesTheCsrfToken(): void
    {
        $app = $this->app();
        $token = $this->visit($app);

        $login = $this->post($app, '/login', $token);
        self::assertSame(200, $login->getStatusCode(), (string) $login->getContent());

        $stale = $this->post($app, '/login', $token);
        self::assertSame(403, $stale->getStatusCode(), 'a token read before the login does not validate after it');

        $fresh = $this->cookie($login, 'XSRF-TOKEN');
        self::assertNotNull($fresh, 'the login response carries a new token');
        self::assertNotSame($token, $fresh);
        self::assertSame(200, $this->post($app, '/login', $fresh)->getStatusCode());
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
     * A first visit: the XSRF token the response hands out. The test storage
     * keeps the session in the one session service of the composition, so the
     * requests of one application share it without a cookie.
     */
    private function visit(StandaloneApp $app): string
    {
        $token = $this->cookie($app->handle($this->request('GET', '/')), 'XSRF-TOKEN');
        self::assertNotNull($token, 'the visit shares a token');

        return $token;
    }

    private function post(StandaloneApp $app, string $path, string $token): Response
    {
        $request = $this->request('POST', $path);
        $request->headers->set('X-XSRF-TOKEN', $token);

        return $app->handle($request);
    }

    private function request(string $method, string $path): Request
    {
        return Request::create($path, $method, server: ['HTTP_ACCEPT' => 'application/json']);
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
