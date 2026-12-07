<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Cache;

use InvalidArgumentException;
use Psr\SimpleCache\CacheInterface as Psr16CacheInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Cache\CacheInterface as CacheContract;

use function is_a;
use function rtrim;
use function sys_get_temp_dir;

/**
 * The cache bindings of the framework defaults (FW-023): one bound
 * {@see AdapterInterface} (service id `cache.app`) serves both PSR-16
 * ({@see Psr16CacheInterface}) and the Symfony Contracts cache
 * ({@see CacheContract}, with stampede protection).
 *
 * A host or component binds its own `cache.app` before {@see self::register()};
 * the framework only fills what is missing. The standalone default is a
 * {@see FilesystemAdapter} that survives across requests; the `test`
 * environment binds {@see ArrayAdapter} so tests never write to disk. The
 * in-memory adapter is never the dev or prod default.
 *
 * @api
 */
final class CacheBindings
{
    /** Service id of the bound pool. */
    public const string SERVICE_ID = 'cache.app';

    /** Service id of the {@see ProxyAdapter} wrapped around a pool without Contracts support. */
    public const string PROXY_SERVICE_ID = 'cache.app.contracts';

    /** Default namespace of the standalone adapter; an application overrides it by binding `cache.app`. */
    public const string DEFAULT_NAMESPACE = 'middag';

    /** The environment that binds the in-memory adapter. */
    public const string TEST_ENVIRONMENT = 'test';

    /**
     * Register `cache.app` (when the host did not), the AdapterInterface and
     * Contracts aliases, and the PSR-16 cache over the pool. Every binding is
     * guarded: what the host or the component already bound wins.
     *
     * @param null|string $cacheDirectory the kernel cache directory; the pool lives in `<dir>/pools/app`. Null uses `sys_get_temp_dir()/middag-cache`
     */
    public static function register(ContainerBuilder $container, ?string $cacheDirectory = null, string $environment = 'prod'): void
    {
        if (!$container->has(self::SERVICE_ID)) {
            $container->setDefinition(self::SERVICE_ID, self::defaultPool($cacheDirectory, $environment));
        }

        if (!$container->has(AdapterInterface::class)) {
            $container->setAlias(AdapterInterface::class, self::SERVICE_ID);
        }

        if (!$container->has(CacheContract::class)) {
            $container->setAlias(CacheContract::class, self::contractsServiceId($container));
        }

        if (!$container->has(Psr16CacheInterface::class)) {
            $container->register(Psr16CacheInterface::class, Psr16Cache::class)
                ->setArguments([new Reference(self::SERVICE_ID)]);
        }
    }

    /**
     * The standalone default pool: a filesystem adapter, or an array adapter in
     * the `test` environment. The standalone composition passes its own
     * directory and a namespace seeded by the project directory.
     */
    public static function defaultPool(?string $cacheDirectory, string $environment = 'prod', string $namespace = self::DEFAULT_NAMESPACE): Definition
    {
        if (self::TEST_ENVIRONMENT === $environment) {
            return new Definition(ArrayAdapter::class);
        }

        return (new Definition(FilesystemAdapter::class))
            ->setFactory([self::class, 'createFilesystemAdapter'])
            ->setArguments([self::poolDirectory($cacheDirectory), $namespace]);
    }

    /**
     * The directory of the standalone pool.
     */
    public static function poolDirectory(?string $cacheDirectory): string
    {
        if (null === $cacheDirectory || '' === $cacheDirectory) {
            return sys_get_temp_dir() . '/middag-cache';
        }

        return rtrim($cacheDirectory, '/\\') . '/pools/app';
    }

    /**
     * Build the standalone filesystem adapter.
     *
     * An empty directory is a configuration error and throws: it never falls
     * back to a memory pool or to the current working directory.
     *
     * @throws InvalidArgumentException when the directory is empty
     */
    public static function createFilesystemAdapter(string $directory, string $namespace = self::DEFAULT_NAMESPACE, int $defaultLifetime = 0): FilesystemAdapter
    {
        if ('' === $directory) {
            throw new InvalidArgumentException('The cache directory is empty; the framework does not fall back to an in-memory cache.');
        }

        return new FilesystemAdapter($namespace, $defaultLifetime, $directory);
    }

    /**
     * The service id that answers the Contracts cache: `cache.app` itself when
     * its class implements it, else a {@see ProxyAdapter} over `cache.app`.
     */
    private static function contractsServiceId(ContainerBuilder $container): string
    {
        $class = $container->findDefinition(self::SERVICE_ID)->getClass();

        if (null !== $class && is_a($class, CacheContract::class, true)) {
            return self::SERVICE_ID;
        }

        if (!$container->has(self::PROXY_SERVICE_ID)) {
            $container->register(self::PROXY_SERVICE_ID, ProxyAdapter::class)
                ->setArguments([new Reference(self::SERVICE_ID)]);
        }

        return self::PROXY_SERVICE_ID;
    }
}
