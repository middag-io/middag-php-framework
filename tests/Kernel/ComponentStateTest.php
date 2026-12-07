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

use InvalidArgumentException;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Kernel\ComponentIdentity;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Tests\Conformance\Fixture\FixtureHostComponentContext;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

/**
 * FW-015, Component state: the default CSRF token id and the default cache
 * pool carry the component's id, so two components in one process do not
 * share them. The host component name comes first, then the application id
 * of the standalone composition; `middag` is the value of last resort, and a
 * container that falls back to it is reported once.
 *
 * @internal
 */
#[CoversClass(ComponentIdentity::class)]
#[CoversClass(AccessRequirementReader::class)]
#[CoversClass(CacheBindings::class)]
final class ComponentStateTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        ComponentIdentity::reset();
        $this->directory = sys_get_temp_dir() . '/middag-component-state-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        ComponentIdentity::reset();
        (new Filesystem())->remove($this->directory);
    }

    #[Test]
    #[DataProvider('names')]
    public function aNameIsLowerCasedAndEverySeparatorBecomesAnUnderscore(string $name, string $id): void
    {
        self::assertSame($id, ComponentIdentity::normalize($name));
        self::assertMatchesRegularExpression('/^[a-z0-9_]+$/', ComponentIdentity::normalize($name));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'composer name with a hyphen' => ['acme/shop-front', 'acme_shop_front'];

        yield 'dots and upper case' => ['Acme.Shop', 'acme_shop'];

        yield 'moodle frankenstyle' => ['local_middag', 'local_middag'];

        yield 'wordpress slug' => ['Acme-Shop', 'acme_shop'];

        yield 'digits' => ['vendor/app2', 'vendor_app2'];
    }

    #[Test]
    public function twoNamesThatNormalizeAlikeShareTheId(): void
    {
        self::assertSame(ComponentIdentity::normalize('Acme-Shop'), ComponentIdentity::normalize('acme_shop'));
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aNameWithNoLetterOrDigitIsRefused(): void
    {
        foreach (['/', '--', '...', ''] as $name) {
            try {
                ComponentIdentity::normalize($name);
                self::fail('"' . $name . '" was accepted.');
            } catch (InvalidArgumentException) {
            }
        }
    }

    #[Test]
    public function theHostComponentNameWinsOverTheApplicationId(): void
    {
        $logger = $this->logger();
        $reader = new AccessRequirementReader(new FixtureHostComponentContext('Acme-Shop'), 'other_app', $logger);

        self::assertSame('acme_shop', $reader->defaultCsrfTokenId());
        self::assertSame('acme_shop', $reader->forCallable(#[Csrf] static fn (): string => 'x')->csrfTokenId);
        self::assertSame('delete_user', $reader->forCallable(#[Csrf(id: 'delete_user')] static fn (): string => 'x')->csrfTokenId);
        self::assertSame([], $logger->records);
    }

    #[Test]
    public function withoutAHostComponentTheApplicationIdIsTheDefault(): void
    {
        self::assertSame('acme_shop', (new AccessRequirementReader(null, 'acme_shop', $this->logger()))->defaultCsrfTokenId());
    }

    #[Test]
    public function withNeitherTheFallbackIsUsedAndReportedOncePerProcess(): void
    {
        $logger = $this->logger();

        self::assertSame(Csrf::DEFAULT_ID, (new AccessRequirementReader(null, null, $logger))->defaultCsrfTokenId());
        self::assertSame(Csrf::DEFAULT_ID, (new AccessRequirementReader(null, null, $logger))->defaultCsrfTokenId());
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0][0]);
        self::assertStringContainsString('knows no component identity', $logger->records[0][1]);
    }

    #[Test]
    public function twoComponentsInOneProcessGetTheirOwnCsrfIdAndCachePool(): void
    {
        $one = $this->compose('Acme-Shop');
        $two = $this->compose('other_plugin');

        $readerOne = $one->get(HttpKernelFactory::ACCESS_READER_ID);
        $readerTwo = $two->get(HttpKernelFactory::ACCESS_READER_ID);
        self::assertInstanceOf(AccessRequirementReader::class, $readerOne);
        self::assertInstanceOf(AccessRequirementReader::class, $readerTwo);
        self::assertSame('acme_shop', $readerOne->defaultCsrfTokenId());
        self::assertSame('other_plugin', $readerTwo->defaultCsrfTokenId());

        $poolOne = $one->get(CacheBindings::SERVICE_ID);
        $poolTwo = $two->get(CacheBindings::SERVICE_ID);
        self::assertInstanceOf(FilesystemAdapter::class, $poolOne);
        self::assertInstanceOf(FilesystemAdapter::class, $poolTwo);

        $itemOne = $poolOne->getItem('shared_key');
        $itemOne->set('one');

        $poolOne->save($itemOne);
        self::assertFalse($poolTwo->getItem('shared_key')->isHit(), "the second component reads the first one's entry");
    }

    #[Test]
    public function aHostCompositionWithoutAComponentFallsBackAndIsReported(): void
    {
        $container = $this->compose(null);
        $reader = $container->get(HttpKernelFactory::ACCESS_READER_ID);

        self::assertInstanceOf(AccessRequirementReader::class, $reader);
        self::assertSame(Csrf::DEFAULT_ID, $reader->defaultCsrfTokenId());

        // The composition reported it: the once-per-process warning is spent.
        $logger = $this->logger();
        ComponentIdentity::warnFallbackOnce($logger, Csrf::DEFAULT_ID);
        self::assertSame([], $logger->records);
    }

    #[Test]
    public function aDefaultPoolWithoutAnIdentityFallsBackAndIsReportedOncePerProcess(): void
    {
        $logger = $this->logger();

        $pool = CacheBindings::createComponentFilesystemAdapter($this->directory, null, null, $logger);
        CacheBindings::createComponentFilesystemAdapter($this->directory, null, null, $logger);
        (new AccessRequirementReader(null, null, $logger))->defaultCsrfTokenId();

        self::assertInstanceOf(FilesystemAdapter::class, $pool);
        self::assertCount(1, $logger->records, 'the pool and the reader share the once-per-process warning');
        self::assertStringContainsString('default cache pool', $logger->records[0][1]);
        self::assertStringContainsString('CSRF token id', $logger->records[0][1]);
    }

    #[Test]
    public function aDefaultPoolWithAnIdentityWarnsNothing(): void
    {
        $logger = $this->logger();

        CacheBindings::createComponentFilesystemAdapter($this->directory, new FixtureHostComponentContext('acme_shop'), null, $logger);
        CacheBindings::createComponentFilesystemAdapter($this->directory, null, 'acme_shop', $logger);

        self::assertSame([], $logger->records);
    }

    #[Test]
    public function aHostCompositionWithoutAComponentReportsTheFallbackFromTheCachePool(): void
    {
        $container = $this->compose(null);

        self::assertInstanceOf(FilesystemAdapter::class, $container->get(CacheBindings::SERVICE_ID));

        // Only the pool was built, and it spent the once-per-process warning.
        $logger = $this->logger();
        ComponentIdentity::warnFallbackOnce($logger, 'middag');
        self::assertSame([], $logger->records);
    }

    #[Test]
    public function aReaderBuiltByHandWarnsNothing(): void
    {
        self::assertSame(Csrf::DEFAULT_ID, (new AccessRequirementReader())->defaultCsrfTokenId());

        $logger = $this->logger();
        ComponentIdentity::warnFallbackOnce($logger, Csrf::DEFAULT_ID);
        self::assertCount(1, $logger->records, 'a hand-built reader spent the warning');
    }

    #[Test]
    public function theFallbackDirectoryOfThePoolCarriesTheComponentId(): void
    {
        self::assertSame(sys_get_temp_dir() . '/acme_shop-cache', CacheBindings::poolDirectory(null, 'acme_shop'));
        self::assertSame(sys_get_temp_dir() . '/middag-cache', CacheBindings::poolDirectory(null));
        self::assertSame('/var/cache/pools/app', CacheBindings::poolDirectory('/var/cache', 'acme_shop'));
    }

    private function compose(?string $component): ContainerBuilder
    {
        $directory = $this->directory;
        $publish = new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                foreach ([HttpKernelFactory::ACCESS_READER_ID, CacheBindings::SERVICE_ID] as $id) {
                    $container->findDefinition($id)->setPublic(true);
                }
            }
        };

        return ContainerKernel::build(
            configure: static function (ContainerBuilder $container) use ($component, $directory): void {
                // One cache directory for every component: only the namespace keeps them apart.
                $container->setParameter('kernel.cache_dir', $directory);
                $container->setParameter('kernel.environment', 'prod');

                if (null !== $component) {
                    $container->register(HostComponentContextInterface::class, FixtureHostComponentContext::class)
                        ->setArguments([$component]);
                }

                // As FrameworkDefaults does, after the adapter's own bindings.
                CacheBindings::register($container, $directory, 'prod');
            },
            passes: [$publish],
            withComponent: null !== $component,
        )->container;
    }

    /**
     * @return AbstractLogger&object{records: list<array{string, string}>}
     */
    private function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
    }
}
