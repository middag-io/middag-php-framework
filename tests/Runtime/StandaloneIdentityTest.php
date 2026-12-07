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
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Kernel\ComponentIdentity;
use Middag\Framework\Kernel\Container\TestServiceContainerPass;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\SessionCookieOptions;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * FW-015, Component state, in the standalone composition: the application id
 * is the normalized `name` of the project's `composer.json`; it names the
 * session cookie, prefixes the cache pools and is the default CSRF token id.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(SessionCookieOptions::class)]
final class StandaloneIdentityTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/ComposedApp';

    private ?string $temporary = null;

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function setUp(): void
    {
        Environment::reset();
        $this->releaseSlots();
    }

    protected function tearDown(): void
    {
        Environment::reset();
        $this->releaseSlots();

        if (null !== $this->temporary) {
            (new Filesystem())->remove($this->temporary);
        }
    }

    #[Test]
    public function theApplicationIdComesFromTheComposerName(): void
    {
        $app = $this->create(self::APP);

        self::assertSame('example_composed_app', $app->container()->getParameter(ComponentIdentity::PARAMETER));
        self::assertSame('example_composed_app_session', $this->cookieName($app));
    }

    #[Test]
    public function theDefaultCsrfTokenIdIsTheApplicationIdNeverTheFallback(): void
    {
        $locator = $this->create(self::APP)->container()->get(TestServiceContainerPass::ID);
        self::assertInstanceOf(ContainerInterface::class, $locator);

        $reader = $locator->get(HttpKernelFactory::ACCESS_READER_ID);
        self::assertInstanceOf(AccessRequirementReader::class, $reader);
        self::assertSame('example_composed_app', $reader->defaultCsrfTokenId());
    }

    #[Test]
    public function anExplicitCookieNameIsKept(): void
    {
        $app = $this->create(self::APP, new SessionCookieOptions(name: 'SHOPSESSID'));

        self::assertSame('SHOPSESSID', $this->cookieName($app));
    }

    #[Test]
    public function theCachePoolsStartWithTheApplicationId(): void
    {
        $namespace = StandaloneBootstrap::cacheNamespace('example_composed_app', '/srv/app', 'prod', 'app');

        self::assertMatchesRegularExpression('/^example_composed_app-[A-Za-z0-9_.-]+$/', $namespace);
        self::assertNotSame($namespace, StandaloneBootstrap::cacheNamespace('example_composed_app', '/srv/other', 'prod', 'app'));
    }

    #[Test]
    public function aProjectWithoutAComposerNameIsRefused(): void
    {
        $this->temporary = sys_get_temp_dir() . '/middag-identity-' . bin2hex(random_bytes(4));
        (new Filesystem())->mirror(self::APP, $this->temporary);
        file_put_contents($this->temporary . '/composer.json', (string) json_encode(['autoload' => ['psr-4' => ['Middag\Framework\Tests\Fixtures\ComposedApp\src\\' => 'src/']]]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('has no "name"');

        $this->create($this->temporary);
    }

    private function create(string $projectDir, SessionCookieOptions $cookie = new SessionCookieOptions()): StandaloneApp
    {
        $this->releaseSlots();

        return StandaloneApp::create(projectDir: $projectDir, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', cookie: $cookie);
    }

    private function cookieName(StandaloneApp $app): string
    {
        $cookie = $app->container()->getParameter(StandaloneBootstrap::PREFIX . 'cookie');
        self::assertIsArray($cookie);
        self::assertIsString($cookie['name']);

        return $cookie['name'];
    }

    private function releaseSlots(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}
