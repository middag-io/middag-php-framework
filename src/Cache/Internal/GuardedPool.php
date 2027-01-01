<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Cache\Internal;

use Closure;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Cache\ResettableInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\NamespacedPoolInterface;

use function array_keys;
use function array_map;
use function is_object;
use function serialize;
use function spl_object_id;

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
 * reaches the caller and starts no pause. The two pools inside Symfony's
 * `TagAwareAdapter` are heard too, because it says nothing of their failures; any
 * other pool that keeps pools inside tells only its own.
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

    /** @var list<string> the keys that wait for commit() */
    private array $deferred = [];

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
        foreach ([$pool, ...self::insideOf($pool)] as $told) {
            if ($told instanceof LoggerAwareInterface) {
                $logger = self::propertyOf($told, $told, 'logger');
                $told->setLogger(new FailureListener($pause, $logger instanceof LoggerInterface ? $logger : null));
            }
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

        $stored = false;
        $value = $this->pool->get($key, function (ItemInterface $item, bool &$save) use ($callback, &$stored): mixed {
            $value = $callback($item, $save);

            // The read just failed: do not wait again, now to write.
            if ($this->pause->isPaused() || $this->isInATransaction()) {
                $save = false;
            }

            $this->pause->wasRefused();
            $stored = $save;

            return $value;
        }, $beta, $metadata);

        if ($stored && !$this->pause->wasRefused()) {
            $this->pause->dropRefused($this->idOf($key));
        }

        return $value;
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
        if ($this->isInATransaction()) {
            return $this->forget($item);
        }

        return $this->answers() && $this->written($this->pool->save($item), [$item->getKey()]);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        if ($this->isInATransaction()) {
            return $this->forget($item);
        }

        if (!$this->answers() || !$this->pool->saveDeferred($item)) {
            return false;
        }

        $this->deferred[] = $item->getKey();

        return true;
    }

    public function commit(): bool
    {
        // What was deferred before the transaction stays deferred.
        if ($this->isInATransaction()) {
            return true;
        }

        if (!$this->answers()) {
            return false;
        }

        $deferred = $this->deferred;
        $this->deferred = [];

        return $this->written($this->pool->commit(), $deferred);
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
        if ($keys === []) {
            return true;
        }

        self::validateKeys($keys);
        $pool = $this->pool;

        return $this->clearing('keys ' . serialize($keys), static fn (): bool => $pool->deleteItems($keys), $keys);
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
        $clone->deferred = [];
        // With its length, so "a" and then "b" is never the same as "a b".
        $clone->scope .= serialize($namespace);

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
     * @param array<string>   $keys the keys that it clears, when it clears keys
     */
    protected function clearing(string $what, Closure $work, array $keys = []): bool
    {
        $name = sprintf('pool %d %s%s', spl_object_id($this->pause), $this->scope, $what);
        $clear = function () use ($what, $work, $keys): void {
            $this->clearNow($what, $work, $keys);
        };

        if ($this->transaction?->endIsSeen()) {
            $this->transaction->afterCommit($clear, $name);

            return true;
        }

        $cleared = $this->clearNow($what, $work, $keys);
        $this->transaction?->cleared($clear, $name);

        return $cleared;
    }

    /**
     * @param Closure(): bool $work
     * @param array<string>   $keys
     */
    private function clearNow(string $what, Closure $work, array $keys): bool
    {
        if ($this->pause->mayClear()) {
            // One by one, so a new value of one of them drops its own only.
            $again = $keys === [] ? [$this->scope . $what => $work] : [];

            foreach ($keys as $key) {
                $again[$this->idOf($key)] = fn (): bool => $this->pool->deleteItem($key);
            }

            array_map($this->pause->dropRefused(...), array_keys($again));
            $cleared = $work();

            if (!$this->pause->hasFailedHere()) {
                if ($cleared) {
                    $this->pause->tryRefused();

                    return true;
                }

                array_map($this->pause->keepRefused(...), array_keys($again), $again);

                return false;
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
     * The clearing of one key has this id.
     */
    private function idOf(string $key): string
    {
        return $this->scope . 'keys ' . serialize([$key]);
    }

    /**
     * A new value takes the place of the old one that could not be cleared.
     *
     * @param list<string> $keys
     */
    private function written(bool $written, array $keys): bool
    {
        if ($this->kept($written)) {
            array_map($this->pause->dropRefused(...), array_map($this->idOf(...), $keys));
        }

        $this->pause->tryRefused();

        return $written;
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
     * The pool of the entries and the one of the tags, once when they are the same.
     *
     * @return array<int, object>
     */
    private static function insideOf(CacheItemPoolInterface $pool): array
    {
        $inside = [];

        foreach ($pool instanceof TagAwareAdapter ? ['pool', 'tags'] : [] as $name) {
            $kept = self::propertyOf($pool, TagAwareAdapter::class, $name);
            $inside += $kept === null ? [] : [spl_object_id($kept) => $kept];
        }

        return $inside;
    }

    /**
     * What Symfony keeps in a property and gives no way to read: the logger of
     * `LoggerAwareTrait` and the pools of `TagAwareAdapter`.
     *
     * @param class-string|object $declaring
     */
    private static function propertyOf(object $pool, object|string $declaring, string $name): ?object
    {
        $class = new ReflectionClass($declaring);
        $value = $class->hasProperty($name) && $class->getProperty($name)->isInitialized($pool) ? $class->getProperty($name)->getValue($pool) : null;

        return is_object($value) ? $value : null;
    }
}
