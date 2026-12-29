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
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\LocalFilesystem;
use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Form\EntitySourceRegistry;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Bootstrap\EnvConfigResolver;
use Middag\Framework\Kernel\Bootstrap\NullMaintenanceGate;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\Internal\UnboundPortPass;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Security\Contract\SignatureVerifierInterface;
use Middag\Framework\Security\HmacSignatureVerifier;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixtures\UnboundApp\Module\Context\ContextModule;
use Middag\Framework\Tests\Fixtures\UnboundApp\Module\Picker\PickerModule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\RuntimeException as ContainerRuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * The ports of the standalone composition: a default where an ADR promises
 * one, and a compile error naming the port where none does and a service
 * needs it.
 *
 * @internal
 */
#[CoversClass(StandaloneBootstrap::class)]
#[CoversClass(UnboundPortPass::class)]
#[CoversClass(StandaloneApp::class)]
final class StandalonePortsTest extends TestCase
{
    private const string COMPOSED = __DIR__ . '/../Fixtures/ComposedApp';

    private const string UNBOUND = __DIR__ . '/../Fixtures/UnboundApp';

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove([self::COMPOSED . '/var', self::UNBOUND . '/var']);
    }

    protected function setUp(): void
    {
        $this->releaseSlots();
    }

    protected function tearDown(): void
    {
        Environment::reset();
        $this->releaseSlots();
    }

    #[Test]
    public function thePromisedDefaultsAreBound(): void
    {
        $response = $this->app(self::COMPOSED, [])->handle(Request::create('/ports'));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([
            ConfigResolverInterface::class => EnvConfigResolver::class,
            MaintenanceGateInterface::class => NullMaintenanceGate::class,
            FilesystemInterface::class => LocalFilesystem::class,
            SignatureVerifierInterface::class => HmacSignatureVerifier::class,
            HookManagerInterface::class => HookManager::class,
            'stored' => 'stored',
        ], json_decode((string) $response->getContent(), true));
        self::assertFileExists(StandaloneBootstrap::storageDirectory((string) realpath(self::COMPOSED)) . '/probe.txt');
    }

    #[Test]
    public function theStorageDirectoryOptionMovesTheDefaultFilesystemRoot(): void
    {
        $storage = realpath(self::COMPOSED) . '/var/elsewhere';

        // @phpstan-ignore argument.type (the fixture modules extend AbstractModule)
        $app = StandaloneApp::create(projectDir: self::COMPOSED, authenticator: NoAuthenticator::None, debug: true, accessDefault: AccessDefault::Public, environment: 'test', storageDirectory: $storage . '/');

        self::assertSame(200, $app->handle(Request::create('/ports'))->getStatusCode());
        self::assertFileExists($storage . '/probe.txt');
    }

    #[Test]
    public function aRelativeStorageDirectoryIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "storageDirectory" option must be an absolute path: got "var/storage".');

        StandaloneApp::create(projectDir: self::COMPOSED, authenticator: NoAuthenticator::None, debug: true, accessDefault: AccessDefault::Public, environment: 'test', storageDirectory: 'var/storage');
    }

    #[Test]
    public function anUnboundPortThatNothingNeedsCompiles(): void
    {
        self::assertSame('home', $this->app(self::UNBOUND, [])->handle(Request::create('/'))->getContent());
    }

    /**
     * @param class-string<ContextModule|PickerModule> $module
     */
    #[Test]
    #[DataProvider('unboundPorts')]
    public function anUnboundPortThatAServiceNeedsFailsTheCompile(string $module, string $port): void
    {
        $this->expectException(ContainerRuntimeException::class);
        $this->expectExceptionMessage(sprintf('has no default %s', $port));
        $this->expectExceptionMessage(sprintf('Bind %s in config/services.php or in a module, or disable the service that needs it.', $port));

        $this->app(self::UNBOUND, [$module]);
    }

    /**
     * @return iterable<string, array{0: class-string, 1: class-string}>
     */
    public static function unboundPorts(): iterable
    {
        yield 'component context' => [ContextModule::class, HostComponentContextInterface::class];

        yield 'entity source registry' => [PickerModule::class, EntitySourceRegistry::class];
    }

    #[Test]
    public function aServiceThatTakesAPortOnlyWhenItIsBoundCompilesWithoutIt(): void
    {
        $container = new ContainerBuilder();
        FrameworkDefaults::register($container);
        $container->getAlias(FormValidatorInterface::class)->setPublic(true);
        $container->addCompilerPass(new UnboundPortPass());
        $container->compile();

        $validator = $container->get(FormValidatorInterface::class);
        self::assertInstanceOf(FormValidatorInterface::class, $validator);
        self::assertArrayHasKey('owner', $validator->validate([FieldFactory::entityPicker('owner')->source('users')], ['owner' => '1']));
    }

    /**
     * @param list<class-string> $modules
     */
    private function app(string $projectDir, array $modules): StandaloneApp
    {
        // @phpstan-ignore argument.type (the fixture modules extend AbstractModule)
        return StandaloneApp::create(projectDir: $projectDir, authenticator: NoAuthenticator::None, debug: true, accessDefault: AccessDefault::Public, environment: 'test', modules: $modules);
    }

    private function releaseSlots(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}
