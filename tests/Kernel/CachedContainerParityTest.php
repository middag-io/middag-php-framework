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
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixture\PrivateDefaults\src\AnonymousAuthenticator;
use Middag\Framework\Tests\Kernel\Facade\Fixture\FakeGreeter;
use Middag\Framework\Tests\Kernel\Facade\Fixture\GreeterFacade;
use Middag\Framework\Tests\Kernel\Facade\Fixture\GreeterInterface;
use Middag\Framework\Tests\Kernel\Facade\Fixture\LoudGreeter;
use Middag\Framework\Tests\Kernel\Facade\Fixture\RealGreeter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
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

    protected function tearDown(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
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
        self::assertSame($dispatcher, $container->get(EventDispatcherRegistrar::SERVICE_ID));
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

        self::assertFileExists($directory . '/MiddagContainer' . $environment . '.php');
        self::assertFileExists($directory . '/MiddagContainer' . $environment . 'Debug.php');
        self::assertSame(2, $bootstrap->configured, 'one compile per environment and debug flag');

        $again = (new ContainerFactory(cacheDirectory: $directory))->build($bootstrap, [], self::ROOT, self::NAMESPACE);

        self::assertSame(2, $bootstrap->configured, 'a boot that loads the dumped class does not compile');
        self::assertSame($first::class, $again::class);

        AbstractFacade::setFacadeContainer(null);
        (new Filesystem())->remove($directory);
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
