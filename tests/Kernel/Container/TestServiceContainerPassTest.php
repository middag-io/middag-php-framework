<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Container;

use LogicException;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Container\TestServiceContainerPass;
use Middag\Framework\Kernel\Module\ModuleLoader;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Kernel\Module\Fixture\Composition\TestLocatorModule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface as PsrContainerInterface;
use stdClass;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The test-services locator (FW-022, "Test-services locator"): a public
 * `test.service_container` id in the test environment only, a locator of the
 * private services that survive removal, added by the framework and never by
 * a module.
 *
 * @internal
 */
#[CoversClass(TestServiceContainerPass::class)]
#[CoversClass(KernelPasses::class)]
final class TestServiceContainerPassTest extends TestCase
{
    private false|string $previous = false;

    protected function setUp(): void
    {
        $this->previous = getenv('MIDDAG_ENV');
    }

    protected function tearDown(): void
    {
        putenv($this->previous === false ? 'MIDDAG_ENV' : 'MIDDAG_ENV=' . $this->previous);
    }

    #[Test]
    public function theLocatorIsPresentOnlyInTheTestEnvironment(): void
    {
        putenv('MIDDAG_ENV=test');
        $container = $this->kernelContainer();

        self::assertTrue($container->has(TestServiceContainerPass::ID));
        self::assertInstanceOf(PsrContainerInterface::class, $container->get(TestServiceContainerPass::ID));

        foreach (['dev', 'local'] as $environment) {
            putenv('MIDDAG_ENV=' . $environment);
            self::assertFalse($this->kernelContainer()->has(TestServiceContainerPass::ID), $environment);
        }
    }

    #[Test]
    public function theLocatorResolvesAPrivateService(): void
    {
        $builder = $this->builder(Environment::ENV_TEST);
        $builder->compile();

        $locator = $builder->get(TestServiceContainerPass::ID);
        self::assertInstanceOf(PsrContainerInterface::class, $locator);
        self::assertSame($builder->get('app.consumer')->dependency, $locator->get('app.private'));
        self::assertSame($locator->get('app.private'), $locator->get('app.private_alias'), 'a private alias resolves to its service');
        self::assertFalse($locator->has('app.unused'), 'a service the compile removes is not kept alive');

        $dumped = $this->dump($this->builder(Environment::ENV_TEST));
        $dumpedLocator = $dumped->get(TestServiceContainerPass::ID);
        self::assertInstanceOf(PsrContainerInterface::class, $dumpedLocator);
        self::assertFalse($dumped->has('app.private'), 'the service stays private');
        self::assertSame($dumped->get('app.consumer')->dependency, $dumpedLocator->get('app.private'), 'the dumped container');
    }

    #[Test]
    public function aHiddenIdIsLeftOutAsSymfonyLeavesItOut(): void
    {
        $builder = $this->builder(Environment::ENV_TEST);
        $builder->register('.app.hidden', stdClass::class);
        $builder->setAlias('.app.hidden_alias', 'app.private');
        // Two consumers keep the hidden service from being inlined.
        foreach (['app.hidden_one', 'app.hidden_two'] as $id) {
            $builder->register($id, stdClass::class)->setPublic(true)->setProperty('dependency', new Reference('.app.hidden'));
        }

        $builder->compile();

        $locator = $builder->get(TestServiceContainerPass::ID);
        self::assertInstanceOf(PsrContainerInterface::class, $locator);
        self::assertFalse($locator->has('.app.hidden'));
        self::assertFalse($locator->has('.app.hidden_alias'));
        self::assertTrue($locator->has('app.private'));
    }

    #[Test]
    public function theLocatorIsAbsentInProd(): void
    {
        putenv('MIDDAG_ENV=prod');
        self::assertFalse($this->kernelContainer()->has(TestServiceContainerPass::ID));

        $builder = $this->builder(Environment::ENV_PROD);
        $builder->compile();
        self::assertFalse($builder->has(TestServiceContainerPass::ID));
    }

    #[Test]
    public function theLocatorFollowsTheKernelEnvironmentOverTheProcessSignal(): void
    {
        putenv('MIDDAG_ENV=test');
        self::assertFalse($this->kernelContainer(Environment::ENV_PROD)->has(TestServiceContainerPass::ID), 'kernel.environment prod wins over MIDDAG_ENV=test');

        putenv('MIDDAG_ENV=prod');
        self::assertTrue($this->kernelContainer(Environment::ENV_TEST)->has(TestServiceContainerPass::ID), 'kernel.environment test wins over MIDDAG_ENV=prod');
    }

    #[Test]
    public function theModulePassWindowStillRefusesAComponentPass(): void
    {
        putenv('MIDDAG_ENV=test');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(sprintf('The module %s adds a compiler pass in "beforeRemoving" at priority -32', TestLocatorModule::class));

        (new ModuleLoader([TestLocatorModule::class]))->applyTo(new ContainerBuilder());
    }

    private function kernelContainer(?string $kernelEnvironment = null): ContainerBuilder
    {
        $container = new ContainerBuilder();

        if (null !== $kernelEnvironment) {
            $container->setParameter('kernel.environment', $kernelEnvironment);
        }

        KernelPasses::register($container);
        $container->compile();

        return $container;
    }

    private function builder(string $environment): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->register('app.private', stdClass::class);
        $builder->setAlias('app.private_alias', 'app.private');
        $builder->register('app.unused', stdClass::class);
        $builder->register('app.consumer', stdClass::class)
            ->setPublic(true)
            ->setProperty('dependency', new Reference('app.private'));
        // A second consumer keeps the private service from being inlined.
        $builder->register('app.other_consumer', stdClass::class)
            ->setPublic(true)
            ->setProperty('dependency', new Reference('app.private'));

        TestServiceContainerPass::register($builder, $environment);

        return $builder;
    }

    private function dump(ContainerBuilder $builder): Container
    {
        $builder->compile();
        $class = 'MiddagTestLocator' . bin2hex(random_bytes(6));
        $code = (new PhpDumper($builder))->dump(['class' => $class]);
        self::assertIsString($code);
        eval('?>' . $code);

        $container = new $class();
        self::assertInstanceOf(Container::class, $container);

        return $container;
    }
}
