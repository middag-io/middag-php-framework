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

use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Kernel\Fixture\LazyGhostProbe;
use Middag\Framework\Tests\Kernel\Fixture\PingProbe;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Several dumped containers in one process, each with the same lazy service:
 * on PHP < 8.4 every dump carries a generated ghost class, and no two dumps
 * may declare the same ghost name.
 *
 * @internal
 */
#[CoversClass(ContainerFactory::class)]
final class DumpedLazyGhostTest extends TestCase
{
    /** @var list<string> */
    private array $directories = [];

    protected function setUp(): void
    {
        LazyGhostProbe::$built = 0;
    }

    protected function tearDown(): void
    {
        Model::unsetEventDispatcher();

        foreach ($this->directories as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($directory);
        }

        $this->directories = [];
    }

    #[Test]
    public function twoDumpsOfTheSameContainerLoadInOneProcess(): void
    {
        $first = $this->dumped('standalone');
        $second = $this->dumped('standalone');

        self::assertNotSame($first::class, $second::class, 'each dump is its own container class');
        $this->assertLazy($first, 1);
        $this->assertLazy($second, 2);
    }

    #[Test]
    public function twoContainersWithDifferentNamesLoadInOneProcess(): void
    {
        $first = $this->dumped('standalone');
        $second = $this->dumped('other-host');

        self::assertNotSame($first::class, $second::class);
        $this->assertLazy($first, 1);
        $this->assertLazy($second, 2);
    }

    #[Test]
    public function twoContainersWithALazyInterfaceProxyLoadInOneProcess(): void
    {
        $first = $this->dumped('standalone');
        $second = $this->dumped('other-host');

        $proxies = [$first->get('probe.by_interface'), $second->get('probe.by_interface')];

        self::assertInstanceOf(PingProbe::class, $proxies[0]);
        self::assertInstanceOf(PingProbe::class, $proxies[1]);
        self::assertNotSame($proxies[0]::class, $proxies[1]::class, 'each container names its own proxy class');
        self::assertSame('pong', $proxies[1]->ping());
    }

    #[Test]
    #[RequiresPhp('>= 8.4')]
    public function onNativeLazyObjectsTheServiceIsALazyInstanceOfItsOwnClass(): void
    {
        $first = $this->dumped('standalone');
        $second = $this->dumped('other-host');

        foreach ([$first, $second] as $container) {
            $service = $container->get(LazyGhostProbe::class);
            self::assertSame(LazyGhostProbe::class, $service::class, 'no ghost subclass on 8.4+');
            self::assertTrue((new ReflectionClass(LazyGhostProbe::class))->isUninitializedLazyObject($service));
        }
    }

    private function assertLazy(ContainerInterface $container, int $builtAfterUse): void
    {
        $service = $container->get(LazyGhostProbe::class);

        self::assertInstanceOf(LazyGhostProbe::class, $service);
        self::assertSame($builtAfterUse - 1, LazyGhostProbe::$built, 'get() does not run the constructor');
        self::assertSame('pong', $service->ping());
        self::assertSame($builtAfterUse, LazyGhostProbe::$built, 'first use runs the constructor');
    }

    /**
     * A fresh cache directory per call: every call compiles and dumps.
     */
    private function dumped(string $platform): ContainerInterface
    {
        $directory = sys_get_temp_dir() . '/middag-lazy-ghost-' . bin2hex(random_bytes(4));
        $this->directories[] = $directory;

        $container = (new ContainerFactory(cacheDirectory: $directory))->build($this->bootstrap($platform));
        Model::unsetEventDispatcher();

        self::assertNotInstanceOf(ContainerBuilder::class, $container, 'the container is the dumped one');

        return $container;
    }

    private function bootstrap(string $platform): BootstrapInterface
    {
        return new readonly class($platform) implements BootstrapInterface {
            public function __construct(private string $platform) {}

            public function configure(ContainerBuilder $builder): void
            {
                $builder->register(LazyGhostProbe::class, LazyGhostProbe::class)
                    ->setLazy(true)
                    ->setPublic(true);
                $builder->register('probe.by_interface', LazyGhostProbe::class)
                    ->setLazy(true)
                    ->addTag('proxy', ['interface' => PingProbe::class])
                    ->setPublic(true);
            }

            public function platform(): string
            {
                return $this->platform;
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
