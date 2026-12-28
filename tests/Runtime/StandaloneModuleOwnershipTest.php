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

use Composer\InstalledVersions;
use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Bootstrap\BootIsolateFailurePolicy;
use Middag\Framework\Kernel\Contract\BootFailurePolicyInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Alpha\AlphaHooks;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Alpha\AlphaModule;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Alpha\Inner\InnerHooks;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Alpha\Inner\InnerModule;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Counted\CountedModule;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Fragile\FragileModule;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Leaning\LeaningModule;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Off\OffController;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Off\OffModule;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Twin\TwinAModule;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Twin\TwinBModule;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * What a module of the `modules` option owns (FW-025, Modules): the classes
 * under its namespace, minus those of a deeper module, and the hook registers
 * its `HOOKS` list names. A module that is not enabled, or not listed, brings
 * no route, command, service or hook, and each hook runs once per boot, from
 * the module that lists it.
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
        AlphaHooks::$calls = 0;
        InnerHooks::$calls = 0;

        CountedModule::$builds = 0;
        FragileModule::$failsIn = '';
        LeaningModule::$boots = 0;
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
    public function theStartThatCompilesSaysWhichModulesAreOffAndTheNextOneDoesNot(): void
    {
        foreach ([1, 0] as $expected) {
            $log = new TestHandler();
            $this->create([OffModule::class], logger: new Logger('app', [$log]));

            $lines = array_values(array_filter($log->getRecords(), static fn (LogRecord $line): bool => str_contains($line->message, 'Modules that are off')));
            self::assertCount($expected, $lines);

            if ($lines !== []) {
                self::assertSame('off (its isEnabled() answers false)', $lines[0]->context['modules']);
            }

            $this->release();
        }
    }

    /**
     * The container on disk has the names of the classes of the packages.
     */
    #[Test]
    public function aPackageThatChangedStartsAnotherContainer(): void
    {
        $installed = require \dirname(__DIR__, 2) . '/vendor/composer/installed.php';
        $classes = [];

        try {
            foreach (['a1', 'a1', 'b2'] as $reference) {
                $changed = $installed;
                $changed['versions']['example/changed'] = ['reference' => $reference, 'dev_requirement' => false];
                InstalledVersions::reload($changed);
                $classes[] = $this->create([], debug: false)->container()::class;
                $this->release();
            }
        } finally {
            InstalledVersions::reload($installed);
        }

        self::assertSame($classes[0], $classes[1]);
        self::assertNotSame($classes[0], $classes[2]);
    }

    #[Test]
    public function anUnlistedModuleBelowAListedOneDoesNotLoad(): void
    {
        $app = $this->create([AlphaModule::class]);

        self::assertSame(200, $this->statusOf($app, '/alpha'));
        self::assertSame(404, $this->statusOf($app, '/inner'), 'the unlisted inner module answers nothing');
        self::assertSame(1, AlphaHooks::$calls);
        self::assertSame(0, InnerHooks::$calls, 'the parent module does not run the hooks of the module below it');
    }

    #[Test]
    public function eachHookRunsOnceFromTheModuleThatOwnsIt(): void
    {
        $app = $this->create([AlphaModule::class, InnerModule::class]);

        self::assertSame(200, $this->statusOf($app, '/inner'));
        self::assertSame(1, AlphaHooks::$calls);
        self::assertSame(1, InnerHooks::$calls, 'the inner hooks run once, from the inner module');
    }

    #[Test]
    public function twoModulesInOneNamespaceAreRefused(): void
    {
        foreach ([[TwinAModule::class, TwinBModule::class], [TwinAModule::class]] as $modules) {
            try {
                $this->create($modules);
                self::fail('two modules in one namespace are refused');
            } catch (LogicException $e) {
                self::assertStringContainsString(TwinAModule::class, $e->getMessage());
                self::assertStringContainsString(TwinBModule::class, $e->getMessage());
            } finally {
                $this->release();
            }
        }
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

    #[Test]
    public function aModuleOfTheApplicationThatFailsStopsTheStartInBothSteps(): void
    {
        $logger = new RecordingLogger();

        foreach (['register', 'boot'] as $step) {
            FragileModule::$failsIn = $step;

            foreach ([null, new BootIsolateFailurePolicy($logger)] as $policy) {
                try {
                    $this->create([FragileModule::class], failurePolicy: $policy);
                    self::fail('the start stops in ' . $step);
                } catch (RuntimeException $e) {
                    self::assertSame('It broke in ' . $step . '.', $e->getMessage());
                } finally {
                    $this->release();
                }
            }
        }

        self::assertSame(['application', 'application'], array_column(array_column($logger->records, 'context'), 'owner'));
    }

    #[Test]
    public function aThirdPartyModuleThatFailsIsIsolatedWithTheOnesThatNeedItAndTheRestAnswers(): void
    {
        foreach (['register', 'boot'] as $step) {
            FragileModule::$failsIn = $step;
            $logger = new RecordingLogger();
            $app = $this->create(
                [FragileModule::class, LeaningModule::class, AlphaModule::class],
                failurePolicy: new BootIsolateFailurePolicy($logger, thirdParty: [FragileModule::class]),
                logger: $logger,
            );

            self::assertSame(200, $this->statusOf($app, '/alpha'), $step);
            self::assertSame(0, LeaningModule::$boots, 'a module that needs the isolated one is not booted');
            self::assertSame(['fragile'], array_column(array_column(array_filter($logger->records, static fn (array $record): bool => 'critical' === $record['level']), 'context'), 'module'));
            $errors = array_column(array_filter($logger->records, static fn (array $record): bool => 'error' === $record['level']), 'context');
            self::assertSame(['leaning'], array_column($errors, 'module'));
            self::assertSame(['fragile'], array_column($errors, 'missing'));
            $this->release();
        }
    }

    #[Test]
    public function aThirdPartyListOpensNoWayForAModuleOfTheApplication(): void
    {
        FragileModule::$failsIn = 'boot';

        $this->expectExceptionMessage('It broke in boot.');
        $this->create([FragileModule::class, AlphaModule::class], failurePolicy: new BootIsolateFailurePolicy(thirdParty: [AlphaModule::class]));
    }

    /**
     * @param list<class-string<AbstractModule>> $modules
     */
    private function create(array $modules, bool $debug = true, ?BootFailurePolicyInterface $failurePolicy = null, ?LoggerInterface $logger = null): StandaloneApp
    {
        return StandaloneApp::create(
            projectDir: self::APP,
            debug: $debug,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            logger: $logger,
            modules: $modules,
            failurePolicy: $failurePolicy,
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
