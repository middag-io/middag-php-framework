<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\FacadeSwapPass;
use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Kernel\Manager\HookManager;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixture\PrivateDefaults\src\AnonymousAuthenticator;
use Middag\Framework\Tests\Kernel\Facade\Fixture\FakeGreeter;
use Middag\Framework\Tests\Kernel\Facade\Fixture\GreeterFacade;
use Middag\Framework\Tests\Kernel\Facade\Fixture\GreeterInterface;
use Middag\Framework\Tests\Kernel\Facade\Fixture\LoudGreeter;
use Middag\Framework\Tests\Kernel\Facade\Fixture\RealGreeter;
use Middag\Framework\Tests\Kernel\Fixture\SlottedComponent\SlottedFacade;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * The dumped container behaves as the in-memory one.
 *
 * @internal
 */
#[CoversClass(FacadeSwapPass::class)]
#[CoversClass(ContainerFactory::class)]
#[CoversClass(EventDispatcherRegistrar::class)]
final class CachedContainerParityTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../Fixture/PrivateDefaults';

    private const string NAMESPACE = 'Middag\Framework\Tests\Fixture\PrivateDefaults\src';

    private const string OTHER_ROOT = __DIR__ . '/../Fixture/DiscoveryClasses';

    private const string OTHER_NAMESPACE = 'Middag\Framework\Tests\Fixture\DiscoveryClasses\classes';

    protected function tearDown(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function aSwapOfAnAliasAccessorAndAUserDecoratorHoldOnTheDumpedContainer(): void
    {
        $builder = new ContainerBuilder();
        $builder->register(RealGreeter::class, RealGreeter::class);
        $builder->setAlias(GreeterInterface::class, RealGreeter::class);
        $builder->register(LoudGreeter::class, LoudGreeter::class)
            ->setDecoratedService(GreeterInterface::class)
            ->setArguments([new Reference('.inner')]);
        FacadeSwapPass::register($builder, [GreeterFacade::class]);
        $builder->compile();

        $container = $this->dump($builder);
        AbstractFacade::setFacadeContainer($container);

        self::assertInstanceOf(LoudGreeter::class, $container->get(GreeterInterface::class));

        $fake = new FakeGreeter();
        GreeterFacade::swap($fake);
        self::assertSame($fake, $container->get(GreeterInterface::class));

        GreeterFacade::clearResolvedInstance();
        self::assertInstanceOf(LoudGreeter::class, $container->get(GreeterInterface::class));
    }

    #[Test]
    public function aSwapHoldsOnTheDumpedContainer(): void
    {
        $builder = new ContainerBuilder();
        $builder->register(HookManagerInterface::class, HookManager::class);
        FacadeSwapPass::register($builder, [HookFacade::class]);
        $builder->compile();

        $container = $this->dump($builder);
        AbstractFacade::setFacadeContainer($container);

        $original = $container->get(HookManagerInterface::class);
        self::assertInstanceOf(HookManager::class, $original);
        self::assertSame($original, $container->get(HookManagerInterface::class));

        $fake = new HookManager();
        HookFacade::swap($fake);
        self::assertSame($fake, $container->get(HookManagerInterface::class));
        self::assertSame($fake, HookFacade::getFacadeRoot());

        HookFacade::clearResolvedInstance();
        self::assertSame($original, $container->get(HookManagerInterface::class));
        self::assertSame($original, HookFacade::getFacadeRoot());
    }

    #[Test]
    public function theEventDispatcherAndItsListenersHoldOnTheDumpedContainer(): void
    {
        $builder = new ContainerBuilder();
        $builder->register(ParityListener::class, ParityListener::class)->setAutoconfigured(true);
        KernelPasses::register($builder);
        $builder->compile();

        $container = $this->dump($builder);
        $event = new ParityEvent();

        $dispatcher = EventDispatcherRegistrar::resolve($container);
        self::assertSame($event, $dispatcher->dispatch($event));
        self::assertTrue($event->seen);
        self::assertSame($dispatcher, EventDispatcherRegistrar::resolve($container));
    }

    #[Test]
    public function theDumpedContainerHasTheSamePublicIdsAndServicesAsTheCompiledOne(): void
    {
        $directory = $this->cacheDirectory();
        $memory = (new ContainerFactory())->build($this->bootstrap(), [], self::ROOT, self::NAMESPACE);
        $dumpedFactory = new ContainerFactory(cacheDirectory: $directory);
        $dumped = $dumpedFactory->build($this->bootstrap(), [], self::ROOT, self::NAMESPACE);

        self::assertInstanceOf(ContainerBuilder::class, $memory);
        self::assertInstanceOf(Container::class, $dumped);
        self::assertNotInstanceOf(ContainerBuilder::class, $dumped);

        $public = ['service_container'];

        foreach ($memory->getDefinitions() as $id => $definition) {
            // An unset synthetic is not listed by the dumped container.
            if ($definition->isPublic() && !$definition->isSynthetic() && !str_starts_with($id, '.')) {
                $public[] = $id;
            }
        }

        foreach ($memory->getAliases() as $id => $alias) {
            if ($alias->isPublic() && !str_starts_with($id, '.')) {
                $public[] = $id;
            }
        }

        $dumpedIds = array_values(array_filter($dumped->getServiceIds(), static fn (string $id): bool => !str_starts_with($id, '.')));
        sort($public);
        sort($dumpedIds);

        self::assertSame($public, $dumpedIds, 'the same public ids');

        foreach ($dumpedIds as $id) {
            if ($id === 'service_container') {
                continue;
            }

            $expected = $memory->get($id);
            $actual = $dumped->get($id);

            self::assertIsObject($expected, $id);
            self::assertIsObject($actual, $id);
            // The dumped container builds a locator as Symfony's argument subclass of the same locator.
            self::assertTrue($actual instanceof $expected || $expected instanceof $actual, sprintf('%s: %s vs %s', $id, $expected::class, $actual::class));
        }

        $dumpedFactory->reset();
        (new Filesystem())->remove($directory);
    }

    #[Test]
    public function theDumpFileIsKeyedByEnvironmentAndDebugAndALaterBootDoesNotCompile(): void
    {
        $directory = $this->cacheDirectory();
        $environment = ucfirst(Environment::getEnvironment());
        $bootstrap = $this->bootstrap();

        $first = (new ContainerFactory(cacheDirectory: $directory))->build($bootstrap, [], self::ROOT, self::NAMESPACE);
        (new ContainerFactory(cacheDirectory: $directory, debug: true))->build($bootstrap, [], self::ROOT, self::NAMESPACE);

        self::assertCount(1, $this->cacheFiles($directory, 'MiddagContainer' . $environment), 'one cache file without debug');
        self::assertCount(1, $this->cacheFiles($directory, 'MiddagContainer' . $environment . 'Debug'), 'one cache file with debug');
        self::assertSame(2, $bootstrap->configured, 'one compile per environment and debug flag');

        $again = (new ContainerFactory(cacheDirectory: $directory))->build($bootstrap, [], self::ROOT, self::NAMESPACE);

        self::assertSame(2, $bootstrap->configured, 'a boot that loads the dumped class does not compile');
        self::assertSame($first::class, $again::class);

        AbstractFacade::setFacadeContainer(null);
        (new Filesystem())->remove($directory);
    }

    /**
     * The new code would start with the services of the old one.
     */
    #[Test]
    public function anUpdateNeverStartsFromTheContainerOfTheVersionBefore(): void
    {
        $directory = $this->cacheDirectory();
        $bootstrap = $this->bootstrap();
        $classes = [];

        foreach (['1.0.0', '1.1.0', '1.0.0', null, null] as $version) {
            $classes[] = (new ContainerFactory(cacheDirectory: $directory, version: $version))->build($bootstrap, [], self::ROOT, self::NAMESPACE)::class;
            AbstractFacade::setFacadeContainer(null);
            Model::unsetEventDispatcher();
        }

        self::assertCount(3, array_unique($classes));
        self::assertSame([$classes[0], $classes[3]], [$classes[2], $classes[4]]);
        self::assertSame(3, $bootstrap->configured);
        (new Filesystem())->remove($directory);
    }

    #[Test]
    public function twoProjectsSharingACacheDirectoryNeverLoadEachOthersContainer(): void
    {
        $directory = $this->cacheDirectory();
        $bootstrap = $this->bootstrap();

        $a = (new ContainerFactory(cacheDirectory: $directory))->build($bootstrap, [], self::ROOT, self::NAMESPACE);
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        $b = (new ContainerFactory(cacheDirectory: $directory))->build($bootstrap, [], self::OTHER_ROOT, self::OTHER_NAMESPACE, 'classes');

        self::assertSame(2, $bootstrap->configured, 'the second project compiles its own container');
        self::assertNotSame($a::class, $b::class);

        $environment = ucfirst(Environment::getEnvironment());
        self::assertCount(2, $this->cacheFiles($directory, 'MiddagContainer' . $environment));
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();

        $again = (new ContainerFactory(cacheDirectory: $directory))->build($bootstrap, [], self::OTHER_ROOT, self::OTHER_NAMESPACE, 'classes/');
        self::assertSame(2, $bootstrap->configured, 'the same scope loads its own dump');
        self::assertSame($b::class, $again::class);

        AbstractFacade::setFacadeContainer(null);
        (new Filesystem())->remove($directory);
    }

    #[Test]
    public function twoBootstrapsSharingACacheDirectoryWithoutDiscoveryNeverShareADump(): void
    {
        $directory = $this->cacheDirectory();
        $first = new CountingBootstrap();
        $second = new OtherCountingBootstrap();

        $a = (new ContainerFactory(cacheDirectory: $directory))->build($first);
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        $b = (new ContainerFactory(cacheDirectory: $directory))->build($second);

        self::assertSame(1, $first->configured);
        self::assertSame(1, $second->configured, 'the second bootstrap compiles its own container');
        self::assertNotSame($a::class, $b::class);
        self::assertTrue($b->has(OtherCountingBootstrap::ENTRY));
        self::assertFalse($a->has(OtherCountingBootstrap::ENTRY));

        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        (new Filesystem())->remove($directory);
    }

    #[Test]
    public function twoBootstrapClassesOfTheSamePlatformSharingACacheDirectoryNeverShareADump(): void
    {
        $directory = $this->cacheDirectory();
        $first = new CountingBootstrap();
        $second = new SamePlatformBootstrap();

        self::assertSame($first->platform(), $second->platform());

        $a = (new ContainerFactory(cacheDirectory: $directory))->build($first);
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        $b = (new ContainerFactory(cacheDirectory: $directory))->build($second);

        self::assertSame(1, $second->configured, 'the second bootstrap class compiles its own container');
        self::assertNotSame($a::class, $b::class);
        self::assertTrue($b->has(SamePlatformBootstrap::ENTRY));
        self::assertFalse($a->has(SamePlatformBootstrap::ENTRY));

        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        (new Filesystem())->remove($directory);
    }

    #[Test]
    public function aDumpMadeWithoutAFacadeBaseIsNotReusedByABuildWithOne(): void
    {
        $directory = $this->cacheDirectory();
        $bootstrap = new CountingBootstrap();

        (new ContainerFactory(cacheDirectory: $directory))->build($bootstrap);
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();

        try {
            (new ContainerFactory(cacheDirectory: $directory))->build($bootstrap, facadeBase: SlottedFacade::class);
            self::fail('the warm boot with a facade base compiles and refuses the default slot');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('[' . HookFacade::class . '] on the default slot', $logicException->getMessage());
        } finally {
            SlottedFacade::setFacadeContainer(null);
            (new Filesystem())->remove($directory);
        }

        self::assertSame(2, $bootstrap->configured, 'the build with a facade base compiled its own container');
    }

    #[Test]
    public function kernelDebugFollowsTheFactoryDebugFlagWhenTheBootstrapDoesNotSetIt(): void
    {
        $debug = (new ContainerFactory(debug: true))->build(new OtherCountingBootstrap());
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        $plain = (new ContainerFactory())->build(new OtherCountingBootstrap());

        self::assertTrue($debug->getParameter('kernel.debug'));
        self::assertFalse($plain->getParameter('kernel.debug'));

        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function inDebugAChangedBootstrapRecompilesAndWithoutDebugItDoesNot(): void
    {
        foreach ([true, false] as $debug) {
            $directory = $this->cacheDirectory();
            $bootstrap = new CountingBootstrap();
            $file = (string) (new ReflectionClass($bootstrap))->getFileName();
            $mtime = (int) filemtime($file);

            try {
                $first = (new ContainerFactory(cacheDirectory: $directory, debug: $debug))->build($bootstrap);
                AbstractFacade::setFacadeContainer(null);
                Model::unsetEventDispatcher();

                // Date the bootstrap file after the dump, as an edit of it would; the dump stays untouched.
                // The checkout mtime may be far in the past, so date it from now, not from the old mtime.
                touch($file, max($mtime, time()) + 100);
                clearstatcache(true, $file);

                $again = (new ContainerFactory(cacheDirectory: $directory, debug: $debug))->build($bootstrap);

                if ($debug) {
                    self::assertSame(2, $bootstrap->configured, 'debug recompiles when the bootstrap changes');
                    self::assertNotSame($first::class, $again::class);
                } else {
                    self::assertSame(1, $bootstrap->configured, 'without debug the dump is trusted');
                    self::assertSame($first::class, $again::class);
                }
            } finally {
                touch($file, $mtime);
                clearstatcache(true, $file);
                AbstractFacade::setFacadeContainer(null);
                Model::unsetEventDispatcher();
                (new Filesystem())->remove($directory);
            }
        }
    }

    #[Test]
    public function withoutACacheDirectoryResourcesAreNotTracked(): void
    {
        $container = (new ContainerFactory())->build($this->bootstrap(), [], self::ROOT, self::NAMESPACE);

        self::assertInstanceOf(ContainerBuilder::class, $container);
        self::assertFalse($container->isTrackingResources());
    }

    #[Test]
    public function aSyntheticServiceIsSetOnTheDumpedContainer(): void
    {
        $directory = $this->cacheDirectory();
        $factory = new ContainerFactory(cacheDirectory: $directory);
        $instance = new stdClass();
        $factory->addSynthetic('host.global', $instance);

        $container = $factory->build($this->bootstrap(), ['host.global' => stdClass::class], self::ROOT, self::NAMESPACE);

        self::assertInstanceOf(Container::class, $container);
        self::assertSame($instance, $container->get('host.global'));

        $factory->reset();
        (new Filesystem())->remove($directory);
    }

    /**
     * @return list<string> the cache files (not the dumped classes) of one base
     */
    private function cacheFiles(string $directory, string $base): array
    {
        return array_values(array_filter(
            glob($directory . '/' . $base . '_*.php') ?: [],
            static fn (string $file): bool => preg_match('/^' . preg_quote($base, '/') . '_[0-9a-f]{16}\.php$/', basename($file)) === 1,
        ));
    }

    private function cacheDirectory(): string
    {
        return sys_get_temp_dir() . '/middag-container-parity-' . bin2hex(random_bytes(4));
    }

    private function bootstrap(): CountingBootstrap
    {
        return new CountingBootstrap();
    }

    private function dump(ContainerBuilder $builder): Container
    {
        $class = 'MiddagSwapParity' . bin2hex(random_bytes(6));
        $code = (new PhpDumper($builder))->dump(['class' => $class]);
        self::assertIsString($code);
        eval('?>' . $code);

        $container = new $class();
        self::assertInstanceOf(Container::class, $container);

        return $container;
    }
}

/**
 * @internal
 */
final class ParityEvent
{
    public bool $seen = false;
}

/**
 * @internal
 */
final class ParityListener
{
    #[AsEventListener]
    public function onParity(ParityEvent $event): void
    {
        $event->seen = true;
    }
}

/**
 * The bootstrap of the parity tests: counts its compiles.
 *
 * @internal
 */
final class CountingBootstrap implements BootstrapInterface
{
    public int $configured = 0;

    public function configure(ContainerBuilder $builder): void
    {
        ++$this->configured;
        $builder->setParameter('kernel.debug', false);
        $builder->register(RouteCollection::class, RouteCollection::class)
            ->setFactory([PrivateByDefaultTest::class, 'routes']);
        $builder->register(RequestContext::class, RequestContext::class);
        $builder->register(HookManagerInterface::class, HookManager::class);
        $builder->setAlias(AuthenticatorInterface::class, AnonymousAuthenticator::class);
        HttpKernelFactory::registerSession($builder, SessionTarget::Standalone, ['mock_storage' => true]);
    }

    public function platform(): string
    {
        return 'standalone';
    }

    public function getProjectRoot(): string
    {
        return '';
    }

    /** @return array<string, mixed> */
    public function getOptions(): array
    {
        return [];
    }
}

/**
 * A second bootstrap of the parity tests: another component, without kernel.debug.
 *
 * @internal
 */
final class OtherCountingBootstrap implements BootstrapInterface
{
    public const string ENTRY = 'other.component.entry';

    public int $configured = 0;

    public function configure(ContainerBuilder $builder): void
    {
        ++$this->configured;
        $builder->register(self::ENTRY, stdClass::class)->setPublic(true);
        $builder->register(RouteCollection::class, RouteCollection::class)
            ->setFactory([PrivateByDefaultTest::class, 'routes']);
        $builder->register(RequestContext::class, RequestContext::class);
        $builder->register(HookManagerInterface::class, HookManager::class);
        $builder->setAlias(AuthenticatorInterface::class, AnonymousAuthenticator::class);
        HttpKernelFactory::registerSession($builder, SessionTarget::Standalone, ['mock_storage' => true]);
    }

    public function platform(): string
    {
        return 'other';
    }

    public function getProjectRoot(): string
    {
        return '';
    }

    /** @return array<string, mixed> */
    public function getOptions(): array
    {
        return [];
    }
}

/**
 * A third bootstrap of the parity tests: the platform of {@see CountingBootstrap}, another class.
 *
 * @internal
 */
final class SamePlatformBootstrap implements BootstrapInterface
{
    public const string ENTRY = 'same.platform.entry';

    public int $configured = 0;

    public function configure(ContainerBuilder $builder): void
    {
        ++$this->configured;
        $builder->register(self::ENTRY, stdClass::class)->setPublic(true);
        $builder->register(RouteCollection::class, RouteCollection::class)
            ->setFactory([PrivateByDefaultTest::class, 'routes']);
        $builder->register(RequestContext::class, RequestContext::class);
        $builder->register(HookManagerInterface::class, HookManager::class);
        $builder->setAlias(AuthenticatorInterface::class, AnonymousAuthenticator::class);
        HttpKernelFactory::registerSession($builder, SessionTarget::Standalone, ['mock_storage' => true]);
    }

    public function platform(): string
    {
        return 'standalone';
    }

    public function getProjectRoot(): string
    {
        return '';
    }

    /** @return array<string, mixed> */
    public function getOptions(): array
    {
        return [];
    }
}
