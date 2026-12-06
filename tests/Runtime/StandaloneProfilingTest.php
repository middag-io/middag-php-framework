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

use Middag\Framework\Bus\DependencyInjection\ProfilingMiddlewarePass;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\ComposedApp\Module\ProfilingModule;
use Middag\Framework\Tests\Fixtures\ComposedApp\Module\RecordingProfileCollector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Exception\NoHandlerForMessageException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The profiling middleware is on the bus only when a profile collector is
 * bound, whenever it is bound before the compile.
 *
 * @internal
 */
#[CoversClass(ProfilingMiddlewarePass::class)]
final class StandaloneProfilingTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/ComposedApp';

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function setUp(): void
    {
        RecordingProfileCollector::$labels = [];
        $this->releaseSlots();
    }

    protected function tearDown(): void
    {
        Environment::reset();
        $this->releaseSlots();
    }

    #[Test]
    public function withoutACollectorTheCompilePassesAndNothingIsProfiled(): void
    {
        $app = $this->app([]);

        $this->dispatch($app);
        self::assertSame([], RecordingProfileCollector::$labels);
    }

    #[Test]
    public function aCollectorBoundByAModuleProfilesTheBus(): void
    {
        $this->dispatch($this->app([ProfilingModule::class]));

        self::assertSame(['bus:' . stdClass::class], RecordingProfileCollector::$labels);
    }

    /**
     * @param list<class-string<ProfilingModule>> $modules
     */
    private function app(array $modules): StandaloneApp
    {
        return StandaloneApp::create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test', modules: $modules);
    }

    private function dispatch(StandaloneApp $app): void
    {
        $bus = $app->container()->get('messenger.bus.default');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        try {
            $bus->dispatch(new stdClass());
            self::fail('a message without a handler is refused');
        } catch (NoHandlerForMessageException) {
            // The profiling middleware records in its finally block.
        }
    }

    private function releaseSlots(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}
