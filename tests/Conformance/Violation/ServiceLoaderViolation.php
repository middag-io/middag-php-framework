<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Kernel\Conformance\ServiceLoaderConformanceTestCase;
use Middag\Framework\Kernel\Contract\ServiceLoaderInterface;
use Middag\Framework\Tests\Conformance\Fixture\ServiceLoaderProject\Catalog\Clock;
use Middag\Framework\Tests\Conformance\Fixture\ServiceLoaderProject\Catalog\Greeter;
use Middag\Framework\Tests\Conformance\Fixture\ServiceLoaderProject\Outside\Untouched;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * A host loader that wires the constructor by hand, keeps the dependency
 * inline instead of registering it, and compiles the container inside
 * `load()`, leaving the host nothing to add.
 *
 * @internal
 */
#[CoversNothing]
final class ServiceLoaderViolation extends ServiceLoaderConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return [
            'loadRegistersTheDiscoveredClassesInTheContainerItWasGiven',
            'aDiscoveredDefinitionCarriesAutowiringMetadataThatResolves',
            'loadLeavesTheContainerOpenSoALaterDefinitionWins',
        ];
    }

    protected function createLoader(ContainerBuilder $container): ServiceLoaderInterface
    {
        return new readonly class($container) implements ServiceLoaderInterface {
            public function __construct(private ContainerBuilder $container) {}

            public function load(): void
            {
                $this->container->setDefinition(Greeter::class, new Definition(Greeter::class, [new Definition(Clock::class)]));
                $this->container->compile();
            }
        };
    }

    protected function serviceClass(): string
    {
        return Greeter::class;
    }

    protected function dependencyClass(): string
    {
        return Clock::class;
    }

    protected function classOutsideTheLoader(): string
    {
        return Untouched::class;
    }
}
