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
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Container\TestServiceContainerPass;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * FW-025: the composition's environment decides. A process signal
 * (`MIDDAG_ENV`, `APP_ENV`) that names another environment is refused before
 * anything is composed, so the discovery, the container and the test-services
 * locator never see two environments.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
final class StandaloneEnvironmentTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/ComposedApp';

    /** @var array<string, false|string> */
    private array $saved = [];

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function setUp(): void
    {
        foreach (['MIDDAG_ENV', 'APP_ENV'] as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
            unset($_SERVER[$name], $_ENV[$name]);
        }

        Environment::reset();
        $this->releaseSlots();
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            putenv(false === $value ? $name : $name . '=' . $value);
            unset($_SERVER[$name], $_ENV[$name]);
        }

        Environment::reset();
        $this->releaseSlots();
    }

    #[Test]
    #[DataProvider('divergences')]
    public function aProcessSignalThatNamesAnotherEnvironmentIsRefused(string $variable, string $value, ?string $environment, bool $debug): void
    {
        putenv($variable . '=' . $value);

        try {
            $this->create($environment, $debug);
            self::fail('The divergence was accepted.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertStringContainsString('make them agree', $invalidArgumentException->getMessage());
        }

        // The refused composition leaves no host hint behind.
        putenv($variable);
        self::assertSame(Environment::ENV_PROD, Environment::getEnvironment());
    }

    /**
     * @return iterable<string, array{string, string, ?string, bool}>
     */
    public static function divergences(): iterable
    {
        yield 'prod against APP_ENV=dev' => ['APP_ENV', 'dev', 'prod', false];

        yield 'prod against APP_ENV=testing' => ['APP_ENV', 'testing', 'prod', false];

        yield 'prod against MIDDAG_ENV=ci' => ['MIDDAG_ENV', 'ci', 'prod', false];

        yield 'test against MIDDAG_ENV=production' => ['MIDDAG_ENV', 'production', 'test', true];

        yield 'no option with debug against APP_ENV=prod' => ['APP_ENV', 'prod', null, true];
    }

    #[Test]
    #[DataProvider('agreements')]
    public function aMatchingOrAbsentSignalIsAccepted(?string $variable, string $value, ?string $environment, bool $debug, string $expected): void
    {
        if (null !== $variable) {
            putenv($variable . '=' . $value);
        }

        $app = $this->create($environment, $debug);

        self::assertSame($expected, Environment::getEnvironment());
        self::assertSame($expected, $app->container()->getParameter('kernel.environment'));
        self::assertSame(Environment::ENV_TEST === $expected, $app->container()->has(TestServiceContainerPass::ID));
    }

    /**
     * @return iterable<string, array{?string, string, ?string, bool, string}>
     */
    public static function agreements(): iterable
    {
        yield 'test and MIDDAG_ENV=ci' => ['MIDDAG_ENV', 'ci', 'test', true, 'test'];

        yield 'prod and APP_ENV=production' => ['APP_ENV', 'production', 'prod', false, 'prod'];

        yield 'dev without a variable' => [null, '', 'dev', true, 'dev'];

        yield 'no option without debug and no variable' => [null, '', null, false, 'prod'];
    }

    #[Test]
    public function aValueADotenvLoaderWroteToServerOrEnvIsReadToo(): void
    {
        foreach (['_SERVER', '_ENV'] as $bag) {
            $GLOBALS[$bag]['APP_ENV'] = 'dev';

            try {
                $this->create('prod', false);
                self::fail('The ' . $bag . ' value was ignored.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('APP_ENV=dev', $exception->getMessage());
            } finally {
                unset($GLOBALS[$bag]['APP_ENV']);
            }
        }
    }

    #[Test]
    public function aCompositionThatFailsALaterCheckLeavesNoHint(): void
    {
        try {
            StandaloneApp::create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::RequireLogin, environment: 'test');
            self::fail('The disagreeing access default was accepted.');
        } catch (InvalidArgumentException) {
            self::assertSame(Environment::ENV_PROD, Environment::getEnvironment());
        }
    }

    private function create(?string $environment, bool $debug): StandaloneApp
    {
        $this->releaseSlots();

        return StandaloneApp::create(projectDir: self::APP, debug: $debug, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: $environment, trustedHosts: ['^localhost$']);
    }

    private function releaseSlots(): void
    {
        // Trusted hosts are process-wide: every composition here starts as a new process would.
        Request::setTrustedHosts([]);
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}
