<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Conformance;

use Middag\Framework\Kernel\Contract\ServiceLoaderInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\AutowirePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The service loader conformance kit (FW-024): every host that discovers its
 * service classes through its own {@see ServiceLoaderInterface} extends this
 * class and supplies a loader over a fixed set of classes, two of which it
 * registers and one of which it does not own.
 *
 * It asserts the contract the kernel relies on: the container is the one given
 * at construction and nothing is registered before `load()` runs; `load()`
 * registers the discovered classes under their own name, with autowiring
 * metadata that resolves instead of arguments wired by hand, and registers
 * nothing outside the resource it was given; and it leaves the container open,
 * so a definition the host registers afterwards still wins and still compiles.
 *
 * @api
 */
abstract class ServiceLoaderConformanceTestCase extends TestCase
{
    #[Test]
    final public function constructionRegistersNothing(): void
    {
        $container = new ContainerBuilder();
        $this->createLoader($container);

        $this->assertFalse($container->has($this->serviceClass()), 'The loader registered at construction: discovery belongs to load().');
        $this->assertFalse($container->has($this->dependencyClass()), 'The loader registered at construction: discovery belongs to load().');
    }

    #[Test]
    final public function loadRegistersTheDiscoveredClassesInTheContainerItWasGiven(): void
    {
        $container = new ContainerBuilder();
        $this->createLoader($container)->load();

        $this->assertTrue($container->has($this->serviceClass()), $this->serviceClass() . ' was not registered.');
        $this->assertTrue($container->has($this->dependencyClass()), $this->dependencyClass() . ' was not registered.');
    }

    #[Test]
    final public function aDiscoveredDefinitionCarriesAutowiringMetadataThatResolves(): void
    {
        $container = new ContainerBuilder();
        $this->createLoader($container)->load();

        $definition = $container->findDefinition($this->serviceClass());

        $this->assertTrue($definition->isAutowired(), 'A discovered definition must carry autowiring metadata.');
        $this->assertSame([], $definition->getArguments(), 'A discovered definition must leave its constructor to autowiring, not wire it by hand.');

        // Symfony's own pass, as the compile runs it: the discovered metadata
        // has to be enough to wire the constructor to the other discovered
        // class. Nothing is made public, so the services stay as the loader
        // registered them.
        (new AutowirePass())->process($container);

        $arguments = $container->findDefinition($this->serviceClass())->getArguments();
        $argument = $arguments[0] ?? null;

        $this->assertCount(1, $arguments, 'Autowiring did not resolve the constructor of the discovered service.');
        $this->assertInstanceOf(Reference::class, $argument);
        $this->assertSame($this->dependencyClass(), (string) $argument, 'The constructor was not wired to the discovered dependency.');
    }

    #[Test]
    final public function aClassTheLoaderDoesNotOwnIsNotRegistered(): void
    {
        $container = new ContainerBuilder();
        $this->createLoader($container)->load();

        $this->assertFalse($container->has($this->classOutsideTheLoader()), $this->classOutsideTheLoader() . ' is outside the loader and was registered.');
    }

    #[Test]
    final public function loadLeavesTheContainerOpenSoALaterDefinitionWins(): void
    {
        $container = new ContainerBuilder();
        $this->createLoader($container)->load();

        $this->assertFalse($container->isCompiled(), 'load() compiled the container: the host can no longer add or replace a definition.');

        $container->setDefinition($this->serviceClass(), new Definition($this->dependencyClass()));

        $this->assertSame($this->dependencyClass(), $container->findDefinition($this->serviceClass())->getClass(), 'The definition the host registered after load() did not replace the discovered one.');

        $container->compile();

        $this->assertTrue($container->isCompiled(), 'The container the loader left behind does not compile.');
    }

    /**
     * A loader that registers into `$container`, over the same resource on
     * every call. Discovery happens in `load()`, not here.
     */
    abstract protected function createLoader(ContainerBuilder $container): ServiceLoaderInterface;

    /**
     * A class the loader discovers, whose constructor takes the class of
     * {@see self::dependencyClass()} and nothing else.
     *
     * @return class-string
     */
    abstract protected function serviceClass(): string;

    /**
     * Another class the loader discovers: the dependency of
     * {@see self::serviceClass()}, constructible with no arguments.
     *
     * @return class-string
     */
    abstract protected function dependencyClass(): string;

    /**
     * A class outside the resource the loader scans, which it must leave alone.
     *
     * @return class-string
     */
    abstract protected function classOutsideTheLoader(): string;
}
