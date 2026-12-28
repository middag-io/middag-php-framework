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
use Middag\Framework\Cache\Internal\FailureMark;
use Middag\Framework\Cache\Internal\FailurePause;
use Middag\Framework\Cache\Internal\GuardedPool;
use Middag\Framework\Cache\Internal\OpenTransaction;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Kernel\ComponentIdentity;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface as Psr16CacheInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Cache\CacheInterface as CacheContract;

use function rtrim;
use function sys_get_temp_dir;

/**
 * The cache bindings of the framework defaults (FW-023): one bound
 * {@see AdapterInterface} (service id `cache.app`) serves both PSR-16
 * ({@see Psr16CacheInterface}) and the Symfony Contracts cache
 * ({@see CacheContract}, with stampede protection).
 *
 * A host or component binds its own `cache.app` before {@see self::register()};
 * the framework only fills what is missing. The default is a
 * {@see FilesystemAdapter} that survives across requests, whose namespace and
 * fallback directory carry the component's id (FW-015, Component state): the
 * host component name, or the application id of the standalone composition; the `test`
 * environment binds {@see ArrayAdapter} so tests never write to disk. The
 * in-memory adapter is never the dev or prod default.
 *
 * What reads the cache by one of its contracts does not wait for a pool that is
 * down: after a failure the pool is not asked for
 * {@see self::DEFAULT_FAILURE_PAUSE} seconds, and counts as empty meanwhile. The
 * other processes of the server read it in a small file of the cache directory,
 * or of the temporary one, and do not ask the pool for a value either.
 * The application changes the number with the container parameter
 * {@see self::FAILURE_PAUSE_PARAMETER}.
 *
 * They also stay out of a transaction, where the pool is neither read nor
 * written, and an entry is cleared after the commit. A host turns that on by
 * binding the {@see AfterCommitQueue} of its transaction manager as a service,
 * under the name of the class; without it the cache knows of no transaction.
 *
 * The service `cache.app` itself is the pool as it was bound, with neither.
 *
 * @api
 */
final class CacheBindings
{
    /** Service id of the bound pool. */
    public const string SERVICE_ID = 'cache.app';

    /** Service id of what the contracts are aliased to: the bound pool, with its pause after a failure and out of a transaction. */
    public const string PROXY_SERVICE_ID = 'cache.app.contracts';

    /** The container parameter with the pause after a failure, in seconds; 0 for none. */
    public const string FAILURE_PAUSE_PARAMETER = 'middag.cache.failure_pause';

    /** For how many seconds a pool that failed is not asked, when the application does not say. */
    public const int DEFAULT_FAILURE_PAUSE = 30;

    /** The environment that binds the in-memory adapter. */
    public const string TEST_ENVIRONMENT = 'test';

    /** The namespace of last resort, for a container that knows no component identity. */
    private const string FALLBACK_ID = 'middag';

    /**
     * Register `cache.app` (when the host did not), the AdapterInterface and
     * Contracts aliases, the PSR-16 cache and the {@see AreaCache}, all over the
     * pool with its pause after a failure and out of a transaction. Every binding is guarded: what
     * the host or the component already bound wins.
     *
     * @param null|string $cacheDirectory the kernel cache directory; the pool lives in `<dir>/pools/app`. Null uses `sys_get_temp_dir()/middag-cache`
     */
    public static function register(ContainerBuilder $container, ?string $cacheDirectory = null, string $environment = 'prod'): void
    {
        if (!$container->has(self::SERVICE_ID)) {
            $container->setDefinition(self::SERVICE_ID, self::componentPool($container, $cacheDirectory, $environment));
        }

        self::registerGuardedPool($container, $cacheDirectory, $environment);

        if (!$container->has(AdapterInterface::class)) {
            $container->setAlias(AdapterInterface::class, self::PROXY_SERVICE_ID);
        }

        if (!$container->has(CacheContract::class)) {
            $container->setAlias(CacheContract::class, self::PROXY_SERVICE_ID);
        }

        if (!$container->has(Psr16CacheInterface::class)) {
            $container->register(Psr16CacheInterface::class, Psr16Cache::class)
                ->setArguments([new Reference(self::PROXY_SERVICE_ID)]);
        }

        if (!$container->has(AreaCache::class)) {
            $container->register(AreaCache::class, AreaCache::class)
                ->setArguments([new Reference(CacheContract::class), new Reference(LoggerInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE)]);
        }
    }

    /**
     * A filesystem pool in `$namespace`, or an array adapter in the `test`
     * environment. The standalone composition passes its own directory and a
     * namespace that starts with the application id.
     */
    public static function defaultPool(?string $cacheDirectory, string $environment, string $namespace): Definition
    {
        if (self::TEST_ENVIRONMENT === $environment) {
            return new Definition(ArrayAdapter::class);
        }

        return (new Definition(FilesystemAdapter::class))
            ->setFactory([self::class, 'createFilesystemAdapter'])
            ->setArguments([self::poolDirectory($cacheDirectory), $namespace]);
    }

    /**
     * The directory of the pool: `<dir>/pools/app`, or without a cache
     * directory `<temp>/<component id>-cache` (`middag-cache` without an id).
     */
    public static function poolDirectory(?string $cacheDirectory, ?string $componentId = null): string
    {
        if (null === $cacheDirectory || '' === $cacheDirectory) {
            return sys_get_temp_dir() . '/' . ($componentId ?? self::FALLBACK_ID) . '-cache';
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
    public static function createFilesystemAdapter(string $directory, string $namespace, int $defaultLifetime = 0): FilesystemAdapter
    {
        if ('' === $directory) {
            throw new InvalidArgumentException('The cache directory is empty; the framework does not fall back to an in-memory cache.');
        }

        return new FilesystemAdapter($namespace, $defaultLifetime, $directory);
    }

    /**
     * The default pool of a container that binds none: its namespace and its
     * fallback directory carry the component's id, read when the pool is
     * built.
     *
     * A pool built without either identity falls back to `middag`, and the
     * first such pool of a process is reported through `$logger`; the
     * container wiring passes one only when it knows neither identity.
     *
     * @internal the factory of the default pool
     */
    public static function createComponentFilesystemAdapter(?string $cacheDirectory, ?HostComponentContextInterface $component, ?string $applicationId, ?LoggerInterface $logger = null): FilesystemAdapter
    {
        $id = ComponentIdentity::resolve($component, $applicationId);

        if (null === $id && $logger instanceof LoggerInterface) {
            ComponentIdentity::warnFallbackOnce($logger, self::FALLBACK_ID);
        }

        return self::createFilesystemAdapter(self::poolDirectory($cacheDirectory, $id), $id ?? self::FALLBACK_ID);
    }

    private static function componentPool(ContainerBuilder $container, ?string $cacheDirectory, string $environment): Definition
    {
        if (self::TEST_ENVIRONMENT === $environment) {
            return new Definition(ArrayAdapter::class);
        }

        return (new Definition(FilesystemAdapter::class))
            ->setFactory([self::class, 'createComponentFilesystemAdapter'])
            ->setArguments([
                $cacheDirectory,
                $container->has(HostComponentContextInterface::class) ? new Reference(HostComponentContextInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE) : null,
                $container->hasParameter(ComponentIdentity::PARAMETER) ? '%' . ComponentIdentity::PARAMETER . '%' : null,
                $container->has(HostComponentContextInterface::class) || $container->hasParameter(ComponentIdentity::PARAMETER) ? null : new Definition(ErrorLogFallbackLogger::class),
            ]);
    }

    private static function registerGuardedPool(ContainerBuilder $container, ?string $cacheDirectory, string $environment): void
    {
        if (!$container->hasParameter(self::FAILURE_PAUSE_PARAMETER)) {
            $container->setParameter(self::FAILURE_PAUSE_PARAMETER, self::DEFAULT_FAILURE_PAUSE);
        }

        if ($container->has(self::PROXY_SERVICE_ID)) {
            return;
        }

        $pause = new Definition(FailurePause::class, ['$seconds' => '%' . self::FAILURE_PAUSE_PARAMETER . '%']);

        if ($container->has(ClockInterface::class)) {
            $pause->setArgument('$clock', new Reference(ClockInterface::class));
        }

        // The tests never write to disk.
        if (self::TEST_ENVIRONMENT !== $environment) {
            $pause->setArgument('$mark', new Definition(FailureMark::class, [$cacheDirectory]));
        }

        $container->register(self::PROXY_SERVICE_ID, GuardedPool::class)
            ->setFactory([GuardedPool::class, 'over'])
            ->setArguments([new Reference(self::SERVICE_ID), $pause, self::openTransaction($container)]);
    }

    /**
     * The standalone composition says it with its connection. A host says it
     * with its queue alone.
     */
    private static function openTransaction(ContainerBuilder $container): Definition|Reference|null
    {
        if ($container->has(OpenTransaction::class)) {
            return new Reference(OpenTransaction::class);
        }

        return $container->has(AfterCommitQueue::class)
            ? new Definition(OpenTransaction::class, [new ServiceClosureArgument(new Reference(AfterCommitQueue::class))])
            : null;
    }
}
