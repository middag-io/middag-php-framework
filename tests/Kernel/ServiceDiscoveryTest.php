<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use Closure;
use InvalidArgumentException;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Kernel\ServiceDiscovery;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;
use Middag\Framework\Tests\Fixture\Discovery\src\AbstractBaseService;
use Middag\Framework\Tests\Fixture\Discovery\src\Billing\Entity\Invoice;
use Middag\Framework\Tests\Fixture\Discovery\src\Contract\IgnoredService;
use Middag\Framework\Tests\Fixture\Discovery\src\Domain\Model\Order;
use Middag\Framework\Tests\Fixture\Discovery\src\Dto\WidgetDto;
use Middag\Framework\Tests\Fixture\Discovery\src\FactoryOnlyService;
use Middag\Framework\Tests\Fixture\Discovery\src\LabelService;
use Middag\Framework\Tests\Fixture\Discovery\src\LazyReportService;
use Middag\Framework\Tests\Fixture\Discovery\src\PlainThing;
use Middag\Framework\Tests\Fixture\Discovery\src\WidgetFacade;
use Middag\Framework\Tests\Fixture\Discovery\src\WidgetInterface;
use Middag\Framework\Tests\Fixture\Discovery\src\WidgetService;
use Middag\Framework\Tests\Fixture\DiscoveryClasses\classes\GadgetService;
use Middag\Framework\Tests\Fixture\DiscoveryClasses\classes\Hidden\HiddenService;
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
use Middag\Framework\Tests\Fixture\DiscoveryUnwirable\src\MailerService;
use Middag\Framework\Tests\Fixture\DiscoveryUnwirableExcluded\src\MailerService as ExcludedMailerService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Service discovery over Symfony's `FileLoader::registerClasses()`: the
 * whole `src/` tree, the default and custom `exclude` globs, `#[Exclude]`,
 * `#[When]`/`#[WhenNot]` with the framework environment, aliases, `#[Lazy]`,
 * facades, `config/services.php` and the order against the host's own
 * definitions.
 *
 * @internal
 */
#[CoversClass(ServiceDiscovery::class)]
#[CoversClass(ContainerFactory::class)]
final class ServiceDiscoveryTest extends TestCase
{
    private const string DISCOVERY = __DIR__ . '/../Fixture/Discovery';

    private const string RULES = __DIR__ . '/../Fixture/DiscoveryRules';

    private const string UNWIRABLE = __DIR__ . '/../Fixture/DiscoveryUnwirable';

    private const string DISCOVERY_NS = 'Middag\Framework\Tests\Fixture\Discovery\src';

    private const string CLASSES = __DIR__ . '/../Fixture/DiscoveryClasses';

    private const string CLASSES_NS = 'Middag\Framework\Tests\Fixture\DiscoveryClasses\classes';

    private const string RULES_NS = 'Middag\Framework\Tests\Fixture\DiscoveryRules\src';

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
        // build() binds the default Model slot; leave it empty for the next test.
        Model::unsetEventDispatcher();
        putenv($this->middagEnv === false ? 'MIDDAG_ENV' : 'MIDDAG_ENV=' . $this->middagEnv);
        putenv($this->appEnv === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnv);
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
    }

    #[Test]
    public function registersEveryClassOfTheResourceWithoutASuffixRule(): void
    {
        $container = $this->discover();

        foreach ([WidgetService::class, PlainThing::class, IgnoredService::class, LazyReportService::class] as $class) {
            self::assertTrue($container->hasDefinition($class), $class);
            self::assertTrue($container->getDefinition($class)->isAutowired(), $class);
            self::assertFalse($container->getDefinition($class)->isPublic(), $class . ' is private by default');
        }

        self::assertFalse($this->isService($container, AbstractBaseService::class), 'an abstract class is not a service');
    }

    #[Test]
    public function theDefaultExcludeSkipsEntityDtoAndDomainModelAtAnyDepth(): void
    {
        $container = $this->discover();

        self::assertFalse($this->isService($container, WidgetDto::class));
        self::assertFalse($this->isService($container, Invoice::class));
        self::assertFalse($this->isService($container, Order::class));
    }

    #[Test]
    public function aCustomExcludeReplacesTheDefault(): void
    {
        $container = new ContainerBuilder();
        ServiceDiscovery::register($container, self::DISCOVERY, self::DISCOVERY_NS, ['{Dto,Contract}']);

        self::assertFalse($this->isService($container, WidgetDto::class));
        self::assertFalse($this->isService($container, IgnoredService::class));
        self::assertTrue($container->hasDefinition(Invoice::class), 'the default exclude no longer applies');
    }

    #[Test]
    public function theExcludeAttributeSkipsAClass(): void
    {
        self::assertFalse($this->isService($this->discover(), FactoryOnlyService::class));

        $rules = $this->discoverRules();
        self::assertFalse($this->isService($rules, ExcludedService::class));
        self::assertSame(HostOwnedService::class, (string) $rules->getAlias(HostOwnedInterface::class), 'an excluded class is not counted as an implementation');
    }

    #[Test]
    public function whenProdRegistersOnlyInProd(): void
    {
        $prod = $this->discoverRules();
        self::assertFalse($this->isService($prod, DevOnlyService::class));
        self::assertFalse($this->isService($prod, NotInProductionService::class));
        self::assertFalse($prod->has('gateway.sandbox'), 'an #[AsAlias] with "when: dev" is not created in prod');

        putenv('MIDDAG_ENV=development');
        self::assertSame(Environment::ENV_DEV, Environment::getEnvironment());

        $dev = $this->discoverRules();
        self::assertTrue($dev->hasDefinition(DevOnlyService::class));
        self::assertTrue($dev->hasDefinition(NotInProductionService::class));
        self::assertSame(StripeGatewayService::class, (string) $dev->getAlias('gateway.sandbox'));
    }

    #[Test]
    public function productionNamesWhatItLeftOutAndTheOtherEnvironmentsNameNothing(): void
    {
        self::assertSame([DevOnlyService::class, NotInProductionService::class], ServiceDiscovery::leftOut($this->discoverRules()), 'a class with #[Exclude] is not one of them');

        putenv('MIDDAG_ENV=dev');
        self::assertSame([], ServiceDiscovery::leftOut($this->discoverRules()));
    }

    #[Test]
    public function productionStartsAndWritesOneLineForEachCompileWithWhatItLeftOut(): void
    {
        $logger = new RecordingLogger();
        $directory = sys_get_temp_dir() . '/middag-left-out-' . bin2hex(random_bytes(6));

        try {
            foreach (['the compile', 'the dump'] as $start) {
                // The debug flag of the host lets nothing in.
                $factory = new ContainerFactory(cacheDirectory: $directory, debug: true);
                $factory->addSynthetic(LoggerInterface::class, $logger);
                $container = $factory->build($this->configured(), [LoggerInterface::class => null], self::RULES, self::RULES_NS);

                self::assertFalse($container->has(DevOnlyService::class), $start);
                $factory->reset();
                self::assertCount(1, $logger->records, $start);
                self::assertSame('warning', $logger->records[0]['level']);
                self::assertSame(['classes' => DevOnlyService::class . ', ' . NotInProductionService::class], $logger->records[0]['context']);
            }
        } finally {
            (new Filesystem())->remove($directory);
        }
    }

    #[Test]
    public function aLoggerThatFailsDoesNotStopTheStart(): void
    {
        $factory = new ContainerFactory();
        $factory->addSynthetic(LoggerInterface::class, new class extends AbstractLogger {
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('The disk is full.');
            }
        });

        self::assertSame($factory->build($this->configured(), [LoggerInterface::class => null], self::RULES, self::RULES_NS), $factory->getContainer());
    }

    #[Test]
    public function singlyImplementedInterfacesAreAliasedAndAmbiguousOnesAreNot(): void
    {
        $container = $this->discover();
        self::assertSame(WidgetService::class, (string) $container->getAlias(WidgetInterface::class));

        $rules = $this->discoverRules();
        self::assertSame(MultiReportService::class, (string) $rules->getAlias(ReportInterface::class));
        self::assertSame(MultiReportService::class, (string) $rules->getAlias(ExportInterface::class));
        self::assertTrue($rules->hasDefinition(EnglishGreeterService::class));
        self::assertFalse($this->isService($rules, GreeterInterface::class), 'two implementations, no alias');
    }

    #[Test]
    public function asAliasPicksAnImplementationAndReplacesAFrameworkDefault(): void
    {
        $container = $this->discoverRules();

        $alias = $container->getAlias(PaymentGatewayInterface::class);
        self::assertSame(StripeGatewayService::class, (string) $alias);
        self::assertTrue($alias->isPublic());

        FrameworkDefaults::register($container);
        self::assertSame(FrozenClockService::class, (string) $container->getAlias(ClockInterface::class), 'the guarded default does not replace it');
    }

    #[Test]
    public function lazy(): void
    {
        $container = $this->discover();
        FrameworkDefaults::register($container);
        PublishForTestPass::publish($container, LazyReportService::class, WidgetService::class);
        $container->compile();

        self::assertTrue($container->getDefinition(LazyReportService::class)->isLazy(), "Symfony's #[Lazy] is read by autoconfiguration");
        self::assertFalse($container->getDefinition(WidgetService::class)->isLazy());
    }

    #[Test]
    public function facadesAreCollectedAndNeverRegistered(): void
    {
        $container = new ContainerBuilder();
        $facades = ServiceDiscovery::register($container, self::DISCOVERY, self::DISCOVERY_NS);

        self::assertSame([WidgetFacade::class], $facades);
        self::assertFalse($this->isService($container, WidgetFacade::class));

        KernelPasses::register($container, $facades);
        $container->compile();
        AbstractFacade::setFacadeContainer($container);

        self::assertSame('widget', WidgetFacade::name());
    }

    #[Test]
    public function servicesFileWins(): void
    {
        $container = $this->discover();
        $container->compile();

        self::assertSame('from services.php', $container->get(LabelService::class)->label);
    }

    #[Test]
    public function aHostDefinitionReplacesTheDiscoveredOne(): void
    {
        $bootstrap = $this->bootstrap(static function (ContainerBuilder $container): void {
            $container->register(ConfiguredService::class, ConfiguredService::class)
                ->setArguments(['host'])
                ->setPublic(true);
            $container->register(ClockInterface::class, NativeClock::class)->setPublic(true);
        });

        $container = (new ContainerFactory())->build($bootstrap, [], self::RULES, self::RULES_NS);

        self::assertSame('host', $container->get(ConfiguredService::class)->label);
        self::assertInstanceOf(NativeClock::class, $container->get(ClockInterface::class), 'the host binding replaces the #[AsAlias] one');
    }

    #[Test]
    public function theContainerFactoryReadsTheNamespaceFromComposerJson(): void
    {
        $container = (new ContainerFactory())->build($this->bootstrap(), [], self::DISCOVERY);

        self::assertInstanceOf(WidgetService::class, $container->get(WidgetInterface::class));
    }

    #[Test]
    public function aProjectWithoutAPsr4EntryForSrcFailsWithHowToPassTheNamespace(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Pass the namespace to ContainerFactory::build() ($namespace)');

        (new ContainerFactory())->build($this->bootstrap(), [], self::RULES);
    }

    #[Test]
    public function sourceDirectoryClassesIsDiscovered(): void
    {
        $container = new ContainerBuilder();
        ServiceDiscovery::register($container, self::CLASSES, self::CLASSES_NS, [], 'classes');

        self::assertTrue($container->hasDefinition(GadgetService::class));
        self::assertTrue($container->hasDefinition(HiddenService::class));
        self::assertFalse(is_dir(self::CLASSES . '/config'), 'no services file: discovery does not need one');
    }

    #[Test]
    public function buildPassesTheSourceDirectory(): void
    {
        $bootstrap = $this->bootstrap(static function (ContainerBuilder $builder): void {
            PublishForTestPass::publish($builder, GadgetService::class);
        });
        $container = (new ContainerFactory())->build($bootstrap, [], self::CLASSES, sourceDirectory: 'classes');

        self::assertInstanceOf(GadgetService::class, $container->get(GadgetService::class));
        self::assertSame(self::CLASSES_NS . '\\', ServiceDiscovery::namespaceFromComposer(self::CLASSES, 'classes'));
    }

    #[Test]
    public function theExcludeIsRelativeToTheSourceDirectory(): void
    {
        $container = new ContainerBuilder();
        ServiceDiscovery::register($container, self::CLASSES, self::CLASSES_NS, ['Hidden'], 'classes/');

        self::assertTrue($container->hasDefinition(GadgetService::class));
        self::assertFalse($this->isService($container, HiddenService::class));
    }

    #[Test]
    public function aMissingSourceDirectoryFails(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"classes/"');

        ServiceDiscovery::register(new ContainerBuilder(), self::DISCOVERY, self::DISCOVERY_NS, [], 'classes');
    }

    #[Test]
    public function anAbsoluteOrParentSourceDirectoryIsRefused(): void
    {
        foreach (['/etc', '../Discovery/src', 'classes/../../x', '', 'C:\src', 'phar://x', '.', './', 'classes/./x'] as $directory) {
            try {
                ServiceDiscovery::register(new ContainerBuilder(), self::CLASSES, self::CLASSES_NS, [], $directory);
                self::fail('accepted "' . $directory . '"');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('relative directory', $exception->getMessage());
            }
        }

        $this->expectException(InvalidArgumentException::class);
        ServiceDiscovery::namespaceFromComposer(self::CLASSES, '../classes');
    }

    #[Test]
    public function aSourceDirectoryWithoutPsr4NeedsTheNamespace(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no autoload.psr-4 entry for "config/"');

        (new ContainerFactory())->build($this->bootstrap(), [], self::DISCOVERY, sourceDirectory: 'config');
    }

    #[Test]
    public function aClassThatCannotBeAutowiredFailsTheCompileUntilItIsExcluded(): void
    {
        $container = new ContainerBuilder();
        ServiceDiscovery::register($container, self::UNWIRABLE, 'Middag\Framework\Tests\Fixture\DiscoveryUnwirable\src');
        // A private class that nothing uses is removed before its autowiring
        // error is reported, as in Symfony; one that is used fails the compile.
        PublishForTestPass::publish($container, MailerService::class);

        try {
            $container->compile();
            self::fail('a used discovered class that cannot be autowired must fail the compile');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString(MailerService::class, $runtimeException->getMessage());
            self::assertStringContainsString('$dsn', $runtimeException->getMessage());
        }

        $excluded = new ContainerBuilder();
        ServiceDiscovery::register($excluded, self::UNWIRABLE, 'Middag\Framework\Tests\Fixture\DiscoveryUnwirable\src', ['MailerService.php']);
        $excluded->compile();

        self::assertFalse($this->isService($excluded, MailerService::class));
    }

    #[Test]
    public function aClassThatCannotBeAutowiredCompilesOnceMarkedWithExclude(): void
    {
        $container = new ContainerBuilder();
        ServiceDiscovery::register($container, __DIR__ . '/../Fixture/DiscoveryUnwirableExcluded', 'Middag\Framework\Tests\Fixture\DiscoveryUnwirableExcluded\src');
        $container->compile();

        self::assertFalse($container->has(ExcludedMailerService::class));
    }

    /**
     * A discovered service: Symfony keeps an excluded class as an abstract
     * definition tagged `container.excluded`, removed at compile.
     */
    private function isService(ContainerBuilder $container, string $id): bool
    {
        if ($container->hasAlias($id)) {
            return true;
        }

        return $container->hasDefinition($id)
            && !$container->getDefinition($id)->isAbstract()
            && !$container->getDefinition($id)->hasTag('container.excluded');
    }

    private function discover(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        ServiceDiscovery::register($container, self::DISCOVERY, self::DISCOVERY_NS);

        return $container;
    }

    private function discoverRules(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        ServiceDiscovery::register($container, self::RULES, self::RULES_NS);

        return $container;
    }

    private function configured(): BootstrapInterface
    {
        return $this->bootstrap(static function (ContainerBuilder $container): void {
            $container->register(ConfiguredService::class, ConfiguredService::class)->setArguments(['host']);
        });
    }

    /**
     * @param null|Closure(ContainerBuilder): void $configure
     */
    private function bootstrap(?Closure $configure = null): BootstrapInterface
    {
        return new readonly class($configure) implements BootstrapInterface {
            public function __construct(private ?Closure $configure) {}

            public function configure(ContainerBuilder $builder): void
            {
                if ($this->configure instanceof Closure) {
                    ($this->configure)($builder);
                }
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
        };
    }
}
