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

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Counted\CountedModule;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Off\OffController;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Off\OffModule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * What a module of the `modules` option owns (FW-025, Modules): the classes
 * under its namespace, minus those of a deeper module. A module that is not
 * enabled, or not listed, brings no route, command, service or hook, and each
 * hook runs once per boot, from the module that owns it.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
final class StandaloneModuleOwnershipTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/ModularApp';

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
        CountedModule::$builds = 0;
    }

    protected function tearDown(): void
    {
        $this->release();
        (new Filesystem())->remove(self::APP . '/var');
    }

    #[Test]
    public function aDisabledModuleHasNoRouteNoCommandAndNoService(): void
    {
        $app = $this->create([OffModule::class]);

        self::assertSame(404, $this->statusOf($app, '/off'));
        self::assertFalse($app->console()->has('off:run'), 'the command of a disabled module does not exist');
        self::assertFalse($app->container()->has(OffController::class));
        self::assertSame(200, $this->statusOf($app, '/ping'), 'the project source still answers');
    }

    #[Test]
    public function aWarmBootDoesNotBuildTheModulesAgain(): void
    {
        $this->create([CountedModule::class], debug: false);
        $this->release();
        $app = $this->create([CountedModule::class], debug: false);

        self::assertSame(1, CountedModule::$builds, 'build() runs only when the container compiles');
        self::assertSame(200, $this->statusOf($app, '/ping'));
    }

    /**
     * @param list<class-string<\Middag\Framework\Kernel\Module\AbstractModule>> $modules
     */
    private function create(array $modules, bool $debug = true): StandaloneApp
    {
        return StandaloneApp::create(
            projectDir: self::APP,
            debug: $debug,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            trustedHosts: ['^localhost$'],
            environment: 'test',
            modules: $modules,
        );
    }

    private function statusOf(StandaloneApp $app, string $path): int
    {
        return $app->handle(Request::create('http://localhost' . $path))->getStatusCode();
    }

    private function release(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}
