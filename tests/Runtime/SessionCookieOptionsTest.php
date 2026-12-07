<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use InvalidArgumentException;
use Middag\Framework\Http\DependencyInjection\CsrfServices;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\SessionCookieOptions;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionParameter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * The session cookie object of the standalone composition (FW-025, Cookies):
 * always `HttpOnly`, `secure` null follows the request, `none` needs
 * `secure: true`, `secure: false` only with debug, and the `XSRF-TOKEN`
 * cookie takes the same path, domain, secure and SameSite. The HTTP side is
 * proved by `StandaloneAppHttpTest`.
 *
 * @internal
 */
#[CoversClass(SessionCookieOptions::class)]
#[CoversClass(StandaloneApp::class)]
final class SessionCookieOptionsTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/App';

    /** @var array<string, false|string> */
    private array $ini = [];

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::APP . '/var');

        foreach (['name', 'cookie_lifetime', 'cookie_path', 'cookie_domain', 'cookie_samesite', 'cookie_httponly', 'cookie_secure'] as $key) {
            $this->ini[$key] = \ini_get('session.' . $key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->ini as $key => $value) {
            ini_set('session.' . $key, (string) $value);
        }

        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        $this->releaseSlots();
    }

    #[Test]
    public function thereIsNoHttpOnlyField(): void
    {
        $parameters = array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), (new ReflectionClass(SessionCookieOptions::class))->getConstructor()?->getParameters() ?? []);

        self::assertSame(['name', 'lifetime', 'path', 'domain', 'secure', 'sameSite', 'xsrfCookieName'], $parameters);
    }

    #[Test]
    public function theDefaultsFollowTheRequestWithLax(): void
    {
        self::assertSame(
            ['name' => null, 'lifetime' => 0, 'path' => '/', 'domain' => null, 'secure' => null, 'same_site' => 'lax', 'xsrf_cookie_name' => 'XSRF-TOKEN'],
            (new SessionCookieOptions())->toArray(),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('invalid')]
    public function anInvalidCookieIsRefused(array $arguments, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        // @phpstan-ignore argument.type (the invalid values are the point)
        new SessionCookieOptions(...$arguments);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalid(): iterable
    {
        yield 'empty name' => [['name' => ''], 'name'];

        yield 'name with a separator' => [['name' => 'SESS;ID'], 'name'];

        yield 'name with a space' => [['name' => 'SESS ID'], 'name'];

        yield 'negative lifetime' => [['lifetime' => -1], 'lifetime'];

        yield 'unknown SameSite' => [['sameSite' => 'loose'], 'SameSite'];

        yield 'none without secure' => [['sameSite' => 'none'], 'SameSite=None'];

        yield 'none with secure null' => [['sameSite' => 'none', 'secure' => null], 'SameSite=None'];

        yield 'none with secure false' => [['sameSite' => 'none', 'secure' => false], 'SameSite=None'];

        yield 'empty XSRF cookie name' => [['xsrfCookieName' => ''], 'XSRF cookie name'];

        yield 'XSRF cookie name with a separator' => [['xsrfCookieName' => 'XSRF;TOKEN'], 'XSRF cookie name'];

        yield 'XSRF cookie name equal to the session cookie' => [['name' => 'appsess', 'xsrfCookieName' => 'appsess'], 'session cookie name'];
    }

    #[Test]
    public function noneIsAcceptedWithSecureTrue(): void
    {
        self::assertSame('none', (new SessionCookieOptions(secure: true, sameSite: 'none'))->sameSite);
    }

    #[Test]
    public function secureFalseIsRefusedWithoutDebug(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"cookie"');

        $this->create(false, new SessionCookieOptions(secure: false));
    }

    #[Test]
    public function secureFalseIsAcceptedWithDebug(): void
    {
        self::assertInstanceOf(StandaloneApp::class, $this->create(true, new SessionCookieOptions(secure: false)));
    }

    #[Test]
    public function theCookieLayersOverTheSessionIniAndAlwaysSetsHttpOnly(): void
    {
        ini_set('session.cookie_httponly', '0');
        ini_set('session.cookie_secure', '0');

        $this->create(true, new SessionCookieOptions(name: 'COMPONENTSESS', lifetime: 3600, path: '/app', domain: 'example.test', secure: true, sameSite: 'strict'));

        self::assertSame('COMPONENTSESS', \ini_get('session.name'));
        self::assertSame('3600', \ini_get('session.cookie_lifetime'));
        self::assertSame('/app', \ini_get('session.cookie_path'));
        self::assertSame('example.test', \ini_get('session.cookie_domain'));
        self::assertSame('Strict', \ini_get('session.cookie_samesite'));
        self::assertSame('1', \ini_get('session.cookie_httponly'));
        self::assertSame('1', \ini_get('session.cookie_secure'), 'secure: true forces Secure');
    }

    #[Test]
    public function theXsrfCookieSharesTheOptions(): void
    {
        $container = $this->create(true, new SessionCookieOptions(path: '/app', domain: 'example.test', secure: true, sameSite: 'strict'))->container();
        self::assertInstanceOf(ContainerInterface::class, $container);

        self::assertSame('/app', $container->getParameter(CsrfServices::COOKIE_PATH_PARAMETER));
        self::assertSame('example.test', $container->getParameter(CsrfServices::COOKIE_DOMAIN_PARAMETER));
        self::assertTrue($container->getParameter(CsrfServices::COOKIE_SECURE_PARAMETER));
        self::assertSame('strict', $container->getParameter(CsrfServices::COOKIE_SAMESITE_PARAMETER));
        self::assertSame('XSRF-TOKEN', $container->getParameter(CsrfServices::XSRF_COOKIE_NAME_PARAMETER), 'the axios name by default');
    }

    #[Test]
    public function anXsrfCookieNamedAsTheDerivedSessionCookieIsRefusedAtCreate(): void
    {
        // The fixture's application id is example_app, so the session cookie
        // the composition derives is example_app_session.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('session cookie name');

        $this->create(true, new SessionCookieOptions(xsrfCookieName: 'example_app_session'));
    }

    #[Test]
    public function twoApplicationsOnOneOriginNameTheirXsrfCookies(): void
    {
        $container = $this->create(true, new SessionCookieOptions(xsrfCookieName: 'BILLING-XSRF-TOKEN'))->container();
        self::assertInstanceOf(ContainerInterface::class, $container);

        self::assertSame('BILLING-XSRF-TOKEN', $container->getParameter(CsrfServices::XSRF_COOKIE_NAME_PARAMETER));
    }

    private function create(bool $debug, SessionCookieOptions $cookie): StandaloneApp
    {
        $this->releaseSlots();

        return StandaloneApp::create(
            projectDir: self::APP,
            debug: $debug,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            cookie: $cookie,
            trustedHosts: $debug ? [] : ['^localhost$'],
        );
    }

    private function releaseSlots(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}
