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

use Middag\Framework\Kernel\Loader\DiscoveryAliases;
use Middag\Framework\Kernel\Loader\DiscoveryConditions;
use Middag\Framework\Kernel\ServiceProvider;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Fixture\DiscoveryRules\DiscoveryRulesServiceProvider;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\ConfiguredService;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\DevOnlyService;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\EnglishGreeterService;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\ExcludedService;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\ExportInterface;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\FrozenClockService;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\GreeterInterface;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\HostOwnedInterface;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\HostOwnedService;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\MultiReportService;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\NotInProductionService;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\PaymentGatewayInterface;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\ReportInterface;
use Middag\Framework\Tests\Fixture\DiscoveryRules\src\StripeGatewayService;
use Middag\Framework\Tests\Kernel\Fixture\ConflictingDiscoveryAttributes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use ReflectionClass;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

/**
 * Discovery follows Symfony's resource loader: host ids win, an ambiguous
 * interface gets no alias, and #[Exclude], #[When], #[WhenNot] and
 * #[AsAlias] are honoured.
 *
 * @internal
 */
#[CoversClass(ServiceProvider::class)]
#[CoversClass(DiscoveryAliases::class)]
#[CoversClass(DiscoveryConditions::class)]
final class ServiceProviderDiscoveryRulesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../Fixture/DiscoveryRules';

    private false|string $middagEnv = false;

    private false|string $appEnv = false;

    protected function setUp(): void
    {
        $this->middagEnv = getenv('MIDDAG_ENV');
        $this->appEnv = getenv('APP_ENV');
        putenv('APP_ENV');
        putenv('MIDDAG_ENV=production');
    }

    protected function tearDown(): void
    {
        putenv($this->middagEnv === false ? 'MIDDAG_ENV' : 'MIDDAG_ENV=' . $this->middagEnv);
        putenv($this->appEnv === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnv);
    }

    #[Test]
    public function anInterfaceWithSeveralImplementationsGetsNoAlias(): void
    {
        $container = $this->discover();

        self::assertTrue($container->hasDefinition(EnglishGreeterService::class));
        self::assertFalse($container->has(GreeterInterface::class), 'no "last scanned file wins"');
    }

    #[Test]
    public function aHostAliasForAnAmbiguousInterfaceIsKept(): void
    {
        $container = new ContainerBuilder();
        $container->setAlias(GreeterInterface::class, EnglishGreeterService::class)->setPublic(true);

        $this->discover($container);

        self::assertSame(EnglishGreeterService::class, (string) $container->getAlias(GreeterInterface::class));
    }

    #[Test]
    public function everyProjectInterfaceOfAClassIsAliasedNotOnlyASingleOne(): void
    {
        $container = $this->discover();

        self::assertSame(MultiReportService::class, (string) $container->getAlias(ReportInterface::class));
        self::assertSame(MultiReportService::class, (string) $container->getAlias(ExportInterface::class));
    }

    #[Test]
    public function aHostAliasIsNeverOverwritten(): void
    {
        $container = new ContainerBuilder();
        $container->register('host.owned', HostOwnedService::class)->setPublic(true);
        $container->setAlias(HostOwnedInterface::class, 'host.owned')->setPublic(true);

        $this->discover($container);

        self::assertSame('host.owned', (string) $container->getAlias(HostOwnedInterface::class));
    }

    #[Test]
    public function aHostDefinitionIsNeverReplacedByDiscovery(): void
    {
        $container = new ContainerBuilder();
        $container->register(ConfiguredService::class, ConfiguredService::class)
            ->setArguments(['host'])
            ->setPublic(true);

        $this->discover($container);

        $definition = $container->getDefinition(ConfiguredService::class);
        self::assertSame(['host'], $definition->getArguments());
        self::assertFalse($definition->isAutowired(), 'not swapped for a generic autowired definition');
    }

    #[Test]
    public function excludeSkipsTheClassAndItDoesNotCountAsAnImplementation(): void
    {
        $container = $this->discover();

        self::assertFalse($container->has(ExcludedService::class));
        self::assertSame(HostOwnedService::class, (string) $container->getAlias(HostOwnedInterface::class));
    }

    #[Test]
    public function whenAndWhenNotFollowTheFrameworkEnvironmentInProduction(): void
    {
        $container = $this->discover();

        self::assertFalse($container->has(DevOnlyService::class));
        self::assertFalse($container->has(NotInProductionService::class));
    }

    #[Test]
    public function whenAndWhenNotFollowTheFrameworkEnvironmentInDevelopment(): void
    {
        putenv('MIDDAG_ENV=development');
        self::assertSame(Environment::ENV_DEVELOPMENT, Environment::getEnvironment());

        $container = $this->discover();

        self::assertTrue($container->hasDefinition(DevOnlyService::class));
        self::assertTrue($container->hasDefinition(NotInProductionService::class));
        self::assertSame(StripeGatewayService::class, (string) $container->getAlias('gateway.sandbox'));
    }

    #[Test]
    public function asAliasPicksTheImplementationOfAnAmbiguousInterface(): void
    {
        $container = $this->discover();

        $alias = $container->getAlias(PaymentGatewayInterface::class);
        self::assertSame(StripeGatewayService::class, (string) $alias);
        self::assertTrue($alias->isPublic());
        self::assertFalse($container->has('gateway.sandbox'), 'its "when: dev" alias is not created in production');
    }

    #[Test]
    public function asAliasReplacesAFrameworkDefaultAndAHostBindingAsSymfonyDoes(): void
    {
        $container = $this->discover();
        self::assertSame(FrozenClockService::class, (string) $container->getAlias(ClockInterface::class));

        $hosted = new ContainerBuilder();
        $hosted->register(ClockInterface::class, NativeClock::class)->setPublic(true);
        $this->discover($hosted);

        // Symfony's FileLoader calls setAlias() unconditionally for #[AsAlias].
        self::assertSame(FrozenClockService::class, (string) $hosted->getAlias(ClockInterface::class));
        self::assertFalse($hosted->hasDefinition(ClockInterface::class));
    }

    #[Test]
    public function whenAndWhenNotTogetherIsAnError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('cannot have both #[When] and #[WhenNot]');

        DiscoveryConditions::isExcluded(new ReflectionClass(ConflictingDiscoveryAttributes::class), Environment::ENV_PRODUCTION);
    }

    #[Test]
    public function asAliasWithoutAnIdOnAClassWithSeveralInterfacesIsAnError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Alias cannot be automatically determined');

        (new DiscoveryAliases([]))->collect(new ReflectionClass(ConflictingDiscoveryAttributes::class), [], Environment::ENV_PRODUCTION);
    }

    #[Test]
    public function theSameAsAliasTwiceIsAnError(): void
    {
        $aliases = new DiscoveryAliases([]);
        $aliases->collect(new ReflectionClass(StripeGatewayService::class), [], Environment::ENV_PRODUCTION);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('has already been defined with the #[AsAlias] attribute');

        $aliases->collect(new ReflectionClass(StripeGatewayService::class), [], Environment::ENV_PRODUCTION);
    }

    #[Test]
    public function symfonyShortEnvironmentNamesMatchTheFrameworkOnes(): void
    {
        self::assertTrue(DiscoveryConditions::matches('dev', Environment::ENV_DEVELOPMENT));
        self::assertTrue(DiscoveryConditions::matches('test', Environment::ENV_TESTING));
        self::assertTrue(DiscoveryConditions::matches('prod', Environment::ENV_PRODUCTION));
        self::assertFalse(DiscoveryConditions::matches('staging', Environment::ENV_PRODUCTION), 'an unknown name never matches');
    }

    private function discover(?ContainerBuilder $container = null): ContainerBuilder
    {
        $container ??= new ContainerBuilder();
        DiscoveryRulesServiceProvider::register($container, self::ROOT);

        return $container;
    }
}
