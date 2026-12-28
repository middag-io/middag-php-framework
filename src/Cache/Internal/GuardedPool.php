<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Cache\Internal;

use Closure;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use ReflectionObject;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Cache\ResettableInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\NamespacedPoolInterface;

use function serialize;

/**
 * The bound pool, asked only when it is right to ask it.
 *
 * After a failure of the pool it is not asked for a while, and counts as empty
 * ({@see FailurePause}): nothing is found, nothing is kept, and what was
 * cleared meanwhile is cleared when the pool comes back. The other pages of the
 * server do not ask it for a value either.
 *
 * A failure is what the pool tells to its logger ({@see FailureListener}). An
 * exception that the pool throws, such as the one of a wrong configuration,
 * reaches the caller and starts no pause. A pool that keeps other pools inside
 * tells only its own failures.
 *
 * Inside a transaction the pool is neither read nor written, because what the
 * transaction wrote may be undone ({@see OpenTransaction}). Whoever clears an
 * entry, or stores another value for it, clears it after the commit. Where the
 * end of the transaction is not seen, the entry is cleared at once.
 *
 * @internal
 */
class GuardedPool implements AdapterInterface, CacheInterface, NamespacedPoolInterface, PruneableInterface, ResettableInterface
{
    private string $scope = '';

    final protected function __construct(
        protected AdapterInterface&CacheInterface $pool,
        private readonly FailurePause $pause,
        private readonly ?OpenTransaction $transaction,
        private readonly NullAdapter $empty = new NullAdapter(),
    ) {}

    /**
     * The guard over a pool. One that can be cleared by tag still can.
     */
    public static function over(CacheItemPoolInterface $pool, FailurePause $pause = new FailurePause(), ?OpenTransaction $transaction = null): self
    {
        if ($pool instanceof LoggerAwareInterface) {
            $pool->setLogger(new FailureListener($pause, self::loggerOf($pool)));
        }

        if (!$pool instanceof AdapterInterface || !$pool instanceof CacheInterface) {
            $pool = new ProxyAdapter($pool);
        }

        return $pool instanceof TagAwareAdapterInterface ? new TagAwareGuardedPool($pool, $pause, $transaction) : new self($pool, $pause, $transaction);
    }

    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        CacheItem::validateKey($key);

        if (!$this->answers()) {
            return $this->empty->get($key, $callback, $beta, $metadata);
        }

        return $this->pool->get($key, function (ItemInterface $item, bool &$save) use ($callback): mixed {
            $value = $callback($item, $save);

            // The read just failed: do not wait again, now to write.
            if ($this->pause->isPaused() || $this->isInATransaction()) {
                $save = false;
            }

            return $value;
        }, $beta, $metadata);
    }

    public function getItem(mixed $key): CacheItem
    {
        CacheItem::validateKey($key);

        return $this->answers() ? $this->pool->getItem($key) : $this->empty->getItem($key);
    }

    public function getItems(array $keys = []): iterable
    {
        self::validateKeys($keys);

        return $this->answers() ? $this->pool->getItems($keys) : $this->empty->getItems($keys);
    }

    public function hasItem(mixed $key): bool
    {
        CacheItem::validateKey($key);

        return $this->answers() && $this->pool->hasItem($key);
    }

    public function save(CacheItemInterface $item): bool
    {
        return $this->isInATransaction() ? $this->forget($item) : $this->answers() && $this->kept($this->pool->save($item));
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->isInATransaction() ? $this->forget($item) : $this->answers() && $this->pool->saveDeferred($item);
    }

    public function commit(): bool
    {
        // What was deferred before the transaction stays deferred.
        return $this->isInATransaction() || ($this->answers() && $this->kept($this->pool->commit()));
    }

    public function delete(string $key): bool
    {
        return $this->deleteItem($key);
    }

    public function deleteItem(mixed $key): bool
    {
        return $this->deleteItems([$key]);
    }

    public function deleteItems(array $keys): bool
    {
        self::validateKeys($keys);
        $pool = $this->pool;

        return $this->clearing('keys ' . serialize($keys), static fn (): bool => $pool->deleteItems($keys));
    }

    public function clear(string $prefix = ''): bool
    {
        $pool = $this->pool;

        return $this->clearing('prefix ' . $prefix, static fn (): bool => $pool->clear($prefix));
    }

    public function withSubNamespace(string $namespace): static
    {
        $pool = $this->pool instanceof NamespacedPoolInterface ? $this->pool : new ProxyAdapter($this->pool);

        $clone = clone $this;
        $clone->pool = $pool->withSubNamespace($namespace);
        $clone->scope .= $namespace . ' ';

        return $clone;
    }

    public function prune(): bool
    {
        return $this->pool instanceof PruneableInterface && $this->answers() && $this->pool->prune();
    }

    public function reset(): void
    {
        if ($this->pool instanceof ResettableInterface) {
            $this->pool->reset();
        }
    }

    /**
     * Clear something: after the commit, or now, or when the pool comes back.
     *
     * @param string          $what what is cleared, to keep the same clearing once
     * @param Closure(): bool $work
     */
    protected function clearing(string $what, Closure $work): bool
    {
        if ($this->transaction?->endIsSeen()) {
            $this->transaction->afterCommit(function () use ($what, $work): void {
                $this->clearNow($what, $work);
            });

            return true;
        }

        return $this->clearNow($what, $work);
    }

    /**
     * @param Closure(): bool $work
     */
    private function clearNow(string $what, Closure $work): bool
    {
        if ($this->pause->mayClear()) {
            $cleared = $work();

            if (!$this->pause->hasFailedHere()) {
                return $cleared;
            }
        }

        $this->pause->keep($this->scope . $what, $work);

        return false;
    }

    /**
     * Whether the pool may be asked now.
     */
    private function answers(): bool
    {
        return !$this->isInATransaction() && $this->pause->isOver();
    }

    private function isInATransaction(): bool
    {
        return $this->transaction?->isOpen() ?? false;
    }

    /**
     * A value stored inside a transaction is not kept, and neither is the one
     * that it was to replace.
     */
    private function forget(CacheItemInterface $item): bool
    {
        $this->deleteItem($item->getKey());

        return true;
    }

    /**
     * A pool that is full refuses the value and still answers, and one that is
     * off fails again here, which begins its pause.
     */
    private function kept(bool $kept): bool
    {
        if (!$kept && $this->pause->wasRefused()) {
            $this->pool->hasItem('is_it_there');
        }

        return $kept;
    }

    /**
     * @param array<mixed> $keys
     */
    private static function validateKeys(array $keys): void
    {
        foreach ($keys as $key) {
            CacheItem::validateKey($key);
        }
    }

    /**
     * The logger that the pool has: `LoggerAwareTrait` keeps it in a protected
     * property, and gives no way to read it.
     */
    private static function loggerOf(LoggerAwareInterface $pool): ?LoggerInterface
    {
        $class = new ReflectionObject($pool);
        $logger = $class->hasProperty('logger') && $class->getProperty('logger')->isInitialized($pool) ? $class->getProperty('logger')->getValue($pool) : null;

        return $logger instanceof LoggerInterface ? $logger : null;
    }
}
