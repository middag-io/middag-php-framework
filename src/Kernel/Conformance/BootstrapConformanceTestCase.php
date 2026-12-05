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

use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\FrameworkDefaults;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The bootstrap conformance kit (FW-024): every host that wires its services
 * through its own {@see BootstrapInterface} extends this class and supplies a
 * bootstrap built the way its composition root builds it.
 *
 * @api
 */
abstract class BootstrapConformanceTestCase extends TestCase
{
    #[Test]
    final public function thePlatformIsANonEmptyLowercaseIdentifier(): void
    {
        $platform = $this->createBootstrap()->platform();

        $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_-]*$/', $platform);
        $this->assertSame($platform, $this->createBootstrap()->platform());
    }

    #[Test]
    final public function theProjectRootIsEmptyOrAnExistingDirectory(): void
    {
        $root = $this->createBootstrap()->getProjectRoot();

        if ('' === $root) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertDirectoryExists($root);
    }

    #[Test]
    final public function configureOnAFreshBuilderThrowsNothingAndTheContainerCompilesWithTheFrameworkPasses(): void
    {
        $builder = new ContainerBuilder();

        $this->createBootstrap()->configure($builder);
        $facades = FrameworkDefaults::register($builder);
        KernelPasses::register($builder, $facades);
        $builder->compile();

        $this->assertTrue($builder->isCompiled());
    }

    #[Test]
    final public function configureOnTwoFreshBuildersDefinesTheSameServices(): void
    {
        $first = new ContainerBuilder();
        $second = new ContainerBuilder();

        $this->createBootstrap()->configure($first);
        $this->createBootstrap()->configure($second);

        $this->assertSame(array_keys($first->getDefinitions()), array_keys($second->getDefinitions()));
        $this->assertSame(array_keys($first->getAliases()), array_keys($second->getAliases()));
    }

    #[Test]
    final public function theOptionsAreAnArrayKeyedByName(): void
    {
        $options = $this->createBootstrap()->getOptions();

        $names = array_keys($options);

        $this->assertSame(array_values(array_filter($names, 'is_string')), $names);
    }

    abstract protected function createBootstrap(): BootstrapInterface;
}
