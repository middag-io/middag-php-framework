<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cache;

use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Cache\Internal\GuardedPool;
use Middag\Framework\Tests\Cache\Support\PlainPool;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface as Psr16;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Cache\CacheInterface as CacheContract;

use function file_exists;
use function sys_get_temp_dir;
use function uniqid;

/**
 * @internal
 */
#[CoversClass(CacheBindings::class)]
final class CacheBindingTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/middag-cache-binding-' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    #[Test]
    public function cacheAppServesPsr16AndTheContractsCache(): void
    {
        $container = $this->compile('prod');

        $this->assertInstanceOf(FilesystemAdapter::class, $container->get('cache.app'));
        $this->assertInstanceOf(GuardedPool::class, $container->get(AdapterInterface::class));
        $this->assertSame($container->get(AdapterInterface::class), $container->get(CacheContract::class));
        $this->assertSame('w', $container->get(CacheContract::class)->get('j', static fn (): string => 'w'));
        $this->assertSame('w', $container->get('cache.app')->getItem('j')->get());

        $psr16 = $container->get(Psr16::class);
        $psr16->set('k', 'v');
        $this->assertSame('v', $container->get('cache.app')->getItem('k')->get());
    }

    #[Test]
    public function aPoolWithoutContractsSupportServesThemToo(): void
    {
        $container = new ContainerBuilder();
        $container->register('cache.app', PlainPool::class)->setPublic(true);
        CacheBindings::register($container, $this->directory);
        PublishForTestPass::publish($container, CacheContract::class, Psr16::class);
        $container->compile();

        $contracts = $container->get(CacheContract::class);
        $this->assertInstanceOf(CacheContract::class, $contracts);
        $this->assertSame('computed', $contracts->get('k', static fn (): string => 'computed'));
        $this->assertSame('computed', $container->get(Psr16::class)->get('k'));
    }

    #[Test]
    public function theTestEnvironmentBindsArrayAdapterAndWritesNothingToDisk(): void
    {
        $container = $this->compile('test');

        $this->assertInstanceOf(ArrayAdapter::class, $container->get('cache.app'));
        $container->get(Psr16::class)->set('k', 'v');
        $this->assertFalse(file_exists($this->directory));
    }

    #[Test]
    public function devAndProdNeverBindTheInMemoryAdapterAndTheValueSurvivesAnotherContainer(): void
    {
        foreach (['dev', 'prod'] as $environment) {
            $first = $this->compile($environment);
            $this->assertNotInstanceOf(ArrayAdapter::class, $first->get('cache.app'), $environment);
            $first->get(Psr16::class)->set('persisted_' . $environment, 'v');

            $second = $this->compile($environment);
            $this->assertSame('v', $second->get(Psr16::class)->get('persisted_' . $environment), $environment);
        }
    }

    #[Test]
    public function theStandalonePoolLivesUnderPoolsApp(): void
    {
        $this->assertSame($this->directory . '/pools/app', CacheBindings::poolDirectory($this->directory . '/'));
        $this->assertSame(sys_get_temp_dir() . '/middag-cache', CacheBindings::poolDirectory(null));

        $container = $this->compile('prod');
        $container->get('cache.app')->save($container->get('cache.app')->getItem('x')->set(1));
        $this->assertTrue(file_exists($this->directory . '/pools/app'));
    }

    #[Test]
    public function aHostBindingBeforeTheDefaultWins(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('cache.app', (new Definition(ArrayAdapter::class))->setPublic(true));
        CacheBindings::register($container, $this->directory, 'prod');
        PublishForTestPass::publish($container, 'cache.app', CacheContract::class);
        $container->compile();

        $this->assertInstanceOf(ArrayAdapter::class, $container->get('cache.app'));
        $container->get(CacheContract::class)->get('k', static fn (): string => 'v');
        $this->assertSame('v', $container->get('cache.app')->getItem('k')->get());
    }

    private function compile(string $environment): ContainerBuilder
    {
        $container = new ContainerBuilder();
        CacheBindings::register($container, $this->directory, $environment);
        PublishForTestPass::publish($container, 'cache.app', AdapterInterface::class, CacheContract::class, Psr16::class);
        $container->compile();

        return $container;
    }
}
