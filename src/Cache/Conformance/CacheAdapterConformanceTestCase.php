<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Cache\Conformance;

use Closure;
use Middag\Framework\Cache\AreaCache;
use Middag\Framework\Cache\CacheArea;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Cache\Internal\FailurePause;
use Middag\Framework\Cache\Internal\GuardedPool;
use Middag\Framework\Cache\Internal\OpenTransaction;
use Middag\Framework\Database\AfterCommitQueue;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Cache\CacheInterface as CacheContract;
use Symfony\Contracts\Cache\ItemInterface;
use Throwable;

use function array_diff;
use function sleep;
use function uniqid;

/**
 * The cache adapter conformance kit (FW-023, FW-024): every host that binds its
 * own cache adapter (Moodle MUC, WordPress transients) extends this class in its
 * own test suite and supplies a new adapter over the same backend on each call.
 *
 * It asserts what the framework relies on: a value saved through one instance is
 * read through another (unless the host declares itself per request with
 * {@see self::persistsAcrossInstances()}), TTL is honoured per item,
 * `clear()` after `enableVersioning()` hides old keys, the Contracts `get()`
 * callback runs once, and a misconfigured adapter throws at construction
 * instead of falling back to memory ({@see self::createMisconfigured()}).
 *
 * A backend that fails is not asked again for a while, and what was cleared
 * meanwhile does not come back with it. The library does both around the
 * adapter that it is given, and needs one thing of it: the exception of the
 * backend leaves the `do*()` methods, so `AbstractAdapter` tells it to the
 * logger. A suite that can take its backend down says how in
 * {@see self::breakBackend()}.
 *
 * A backend that answers, and refuses to clear one entry, as when another process
 * holds its row, is another thing: the others are still cleared, and that one is
 * tried again later, by a write or a clearing of the same process. The adapter says it with `false` and with no exception to the
 * logger, since an exception there pauses the whole pool. A suite that can make its
 * backend refuse one says how in {@see self::refuseToClear()}; for the others the
 * kit refuses it in front of the adapter.
 *
 * An entry of a {@see CacheArea} belongs to one customer, and one of another
 * shape or of another format counts as absent.
 *
 * A value that was undone never stays: inside a transaction the pool is neither
 * read nor written, and an entry is cleared after the commit.
 *
 * @api
 */
abstract class CacheAdapterConformanceTestCase extends TestCase
{
    #[Test]
    final public function aValueSavedThroughOneInstanceIsReadThroughAnother(): void
    {
        if (!$this->persistsAcrossInstances()) {
            $this->markTestSkipped('The host declares this adapter per request.');
        }

        $key = $this->key();
        $writer = $this->createAdapter();
        $item = $writer->getItem($key)->set('stored');
        $this->assertTrue($writer->save($item));

        $item = $this->createAdapter()->getItem($key);
        $this->assertTrue($item->isHit());
        $this->assertSame('stored', $item->get());
    }

    #[Test]
    final public function ttlIsHonouredPerItem(): void
    {
        $adapter = $this->createAdapter();
        $short = $this->key('short');
        $long = $this->key('long');

        // Long enough for a loaded machine to ask for the item before its end.
        $adapter->save($adapter->getItem($short)->set('a')->expiresAfter(5));
        $adapter->save($adapter->getItem($long)->set('b')->expiresAfter(3600));
        $this->assertTrue($adapter->hasItem($short));

        sleep(6);

        $reader = $this->createAdapter();
        $this->assertFalse($reader->hasItem($short), 'An expired item is still served.');
        $this->assertFalse($reader->getItem($short)->isHit());
        $this->assertTrue($reader->getItem($long)->isHit(), 'An item with a longer TTL expired with the short one.');
    }

    #[Test]
    final public function clearAfterEnableVersioningHidesOldKeys(): void
    {
        $adapter = $this->createAdapter();
        $this->assertInstanceOf(AbstractAdapter::class, $adapter, 'A host adapter extends AbstractAdapter (FW-023).');

        $adapter->enableVersioning();
        $key = $this->key();
        $adapter->save($adapter->getItem($key)->set('old'));
        $this->assertTrue($adapter->hasItem($key));

        $this->assertTrue($adapter->clear());
        $this->assertFalse($adapter->hasItem($key), 'clear() left an old key readable.');
        $this->assertFalse($adapter->getItem($key)->isHit());

        if ($this->persistsAcrossInstances()) {
            $other = $this->createAdapter();
            $this->assertInstanceOf(AbstractAdapter::class, $other);
            $other->enableVersioning();
            $this->assertFalse($other->hasItem($key), 'clear() did not reach another instance.');
        }
    }

    #[Test]
    final public function theContractsGetCallbackRunsOnce(): void
    {
        $adapter = $this->createAdapter();
        $this->assertInstanceOf(CacheContract::class, $adapter, 'The bound pool serves the Contracts cache (wrap it in ProxyAdapter otherwise).');
        $key = $this->key();
        $calls = 0;
        $callback = static function (ItemInterface $item) use (&$calls): string {
            ++$calls;
            $item->expiresAfter(3600);

            return 'computed-' . $calls;
        };

        $first = $adapter->get($key, $callback, 0.0);
        $second = $adapter->get($key, $callback, 0.0);

        $this->assertSame($first, $second, 'The second read did not return the cached value.');
        $this->assertSame(1, $calls, 'The callback ran again for a cached value.');
    }

    #[Test]
    final public function aMisconfiguredAdapterThrowsAtConstructionAndDoesNotFallBackToMemory(): void
    {
        $misconfigured = $this->createMisconfigured();

        if (!$misconfigured instanceof Closure) {
            $this->markTestSkipped('This adapter has no required configuration.');
        }

        $this->expectException(Throwable::class);
        $misconfigured();
    }

    #[Test]
    final public function aBackendThatFailedIsNotAskedForAWhile(): void
    {
        $clock = new MockClock();
        $pool = $this->createPool($this->createAdapter(), $clock, new AfterCommitQueue(new NullLogger()));
        $key = $this->key();
        $this->assertTrue($pool->save($pool->getItem($key)->set('stored')));

        $repair = $this->breakTheBackendOrSkip();
        $this->assertFalse($pool->getItem($key)->isHit(), 'A backend that is down counts as empty.');
        $repair();

        $this->assertFalse($pool->getItem($key)->isHit(), 'The backend was asked again right after it failed. Its exception has to leave the do*() methods.');
        $clock->sleep(CacheBindings::DEFAULT_FAILURE_PAUSE + 1);
        $this->assertTrue($pool->getItem($key)->isHit(), 'The backend is not asked again after the pause.');
    }

    #[Test]
    final public function whatWasClearedWhileTheBackendWasDownDoesNotComeBack(): void
    {
        $clock = new MockClock();
        $pool = $this->createPool($this->createAdapter(), $clock, new AfterCommitQueue(new NullLogger()));
        $key = $this->key();
        $this->assertTrue($pool->save($pool->getItem($key)->set('old')));

        $repair = $this->breakTheBackendOrSkip();
        $pool->deleteItem($key);
        $repair();

        $clock->sleep(CacheBindings::DEFAULT_FAILURE_PAUSE + 1);
        $this->assertFalse($pool->getItem($key)->isHit(), 'The backend came back with a value that had been cleared.');
    }

    #[Test]
    final public function aClearingThatIsRefusedStopsNoOtherAndIsTriedAgain(): void
    {
        foreach ([true, false] as $theRefusedOneFirst) {
            $adapter = $this->createAdapter();
            [$refused, $free, $another] = [$this->key('refused'), $this->key('free'), $this->key('another')];

            foreach ([$refused, $free] as $key) {
                $this->assertTrue($adapter->save($adapter->getItem($key)->set('old')));
            }

            $repair = $this->refuseToClear($refused);

            if (!$repair instanceof Closure) {
                [$adapter, $repair] = $this->refuseInFrontOf($adapter, $refused);
            }

            $clock = new MockClock();
            $pool = $this->createPool($adapter, $clock, new AfterCommitQueue(new NullLogger()));

            foreach ($theRefusedOneFirst ? [$refused, $free] : [$free, $refused] as $key) {
                $this->assertSame($key === $free, $pool->deleteItem($key), 'The answer says whether the entry was cleared.');
            }

            $this->assertFalse($pool->hasItem($free), 'An entry that was refused kept another one in the cache. The adapter told the refusal as an exception, which pauses the whole pool.');
            $this->assertTrue($pool->save($pool->getItem($free)->set('new')));
            $this->assertSame('new', $pool->getItem($free)->get(), 'An entry that was refused stopped the use of the cache.');
            $repair();

            if ($theRefusedOneFirst) {
                $clock->sleep(CacheBindings::DEFAULT_FAILURE_PAUSE + 1);
                $pool->deleteItem($another);
                $this->assertFalse($pool->hasItem($refused), 'The entry that was refused was not cleared again.');
            } else {
                $this->assertTrue($pool->save($pool->getItem($refused)->set('new')));
                $clock->sleep(CacheBindings::DEFAULT_FAILURE_PAUSE + 1);
                $pool->deleteItem($another);
                $this->assertSame('new', $pool->getItem($refused)->get(), 'The late clearing took a new value out.');
            }
        }
    }

    #[Test]
    final public function aValueOfATransactionThatWasUndoneNeverEnters(): void
    {
        $adapter = $this->createAdapter();
        $transaction = new AfterCommitQueue(new NullLogger());
        $pool = $this->createPool($adapter, new MockClock(), $transaction);
        $key = $this->key();
        $this->assertTrue($pool->save($pool->getItem($key)->set('old')));

        $transaction->open();
        $pool->save($pool->getItem($key)->set('new'));
        $this->assertFalse($pool->getItem($key)->isHit(), 'The cache was read inside a transaction.');
        $this->assertSame('old', $adapter->getItem($key)->get(), 'The cache was written inside a transaction.');
        $transaction->rollback();

        $this->assertSame('old', $pool->getItem($key)->get(), 'What was undone changed the cache.');
    }

    #[Test]
    final public function aClearingInsideATransactionWaitsForItsCommit(): void
    {
        $adapter = $this->createAdapter();
        $transaction = new AfterCommitQueue(new NullLogger());
        $pool = $this->createPool($adapter, new MockClock(), $transaction);
        $key = $this->key();
        $this->assertTrue($pool->save($pool->getItem($key)->set('old')));

        $transaction->open();
        $pool->deleteItem($key);
        $this->assertTrue($adapter->hasItem($key), 'The entry was cleared before the commit, and another reader would store the old value again.');
        $transaction->commit();

        $this->assertFalse($pool->hasItem($key), 'The entry was not cleared after the commit.');
    }

    #[Test]
    final public function anEntryOfAnAreaIsOfOneCustomerAndIsCheckedWhenItComesBack(): void
    {
        $pool = $this->createPool($this->createAdapter(), new MockClock(), new AfterCommitQueue(new NullLogger()));
        $this->assertInstanceOf(CacheContract::class, $pool, 'What the application reads serves the Contracts cache.');
        $cache = new AreaCache($pool);
        $id = uniqid('', true);
        $area = static fn (Closure $accepts, int $format = 1): CacheArea => CacheArea::ofCustomer('conformance', 3600, $accepts, $format);
        $text = $area(is_string(...));

        $this->assertSame('Of A', $cache->remember($text, $id, static fn (): string => 'Of A', 'a'));
        $this->assertSame('Of B', $cache->remember($text, $id, static fn (): string => 'Of B', 'b'), 'A customer read the entry of another.');
        $this->assertSame('Of A', $cache->remember($text, $id, static fn (): string => 'read again', 'a'), 'The entry was not kept.');
        $this->assertSame(['new'], $cache->remember($area(is_array(...)), $id, static fn (): array => ['new'], 'a'), 'An entry of another shape was used.');
        $this->assertSame('v2', $cache->remember($area(is_string(...), 2), $id, static fn (): string => 'v2', 'a'), 'A version of the program read the entry of another.');

        $cache->forget($text, $id, 'b');
        $this->assertSame('B again', $cache->remember($text, $id, static fn (): string => 'B again', 'b'), 'The entry was not cleared.');
    }

    /**
     * A new adapter instance over the same backend on every call.
     */
    abstract protected function createAdapter(): AdapterInterface;

    /**
     * False when the backend lives for one request only; the host documents it.
     */
    protected function persistsAcrossInstances(): bool
    {
        return true;
    }

    /**
     * A closure that builds an adapter with the required configuration left out
     * (for Moodle, no MUC area); it must throw. Null when the adapter has no
     * required configuration.
     *
     * @return null|Closure(): mixed
     */
    protected function createMisconfigured(): ?Closure
    {
        return null;
    }

    /**
     * Take the backend of the adapters down, and answer what brings it back.
     * Null when the suite cannot, and then the two clauses about a backend that
     * failed are skipped.
     *
     * @return null|Closure(): void
     */
    protected function breakBackend(): ?Closure
    {
        return null;
    }

    /**
     * Make the backend refuse to clear one entry while it answers for the others,
     * and answer what lets it go. Null when it cannot, and then the kit refuses it
     * in front of the adapter.
     *
     * @param string $key the key of the pool, already stored
     *
     * @return null|Closure(): void
     */
    protected function refuseToClear(string $key): ?Closure
    {
        return null;
    }

    /**
     * What the application reads and writes: the adapter with the guard that
     * {@see CacheBindings} puts around the bound one. A host whose composition
     * does not use those bindings answers its own.
     *
     * @param AfterCommitQueue $transaction the queue of the transaction manager, which knows whether a transaction is open
     */
    protected function createPool(AdapterInterface $adapter, ClockInterface $clock, AfterCommitQueue $transaction): AdapterInterface
    {
        return GuardedPool::over($adapter, new FailurePause(clock: $clock), new OpenTransaction(static fn (): AfterCommitQueue => $transaction));
    }

    /**
     * @return Closure(): void
     */
    private function breakTheBackendOrSkip(): Closure
    {
        return $this->breakBackend() ?? $this->markTestSkipped('This suite cannot take the backend down.');
    }

    /**
     * @return array{AdapterInterface, Closure(): void} the pool, and what lets the entry go
     */
    private function refuseInFrontOf(AdapterInterface $adapter, string $key): array
    {
        $front = new class($adapter) extends ProxyAdapter {
            public ?string $refused = null;

            public function deleteItem(mixed $key): bool
            {
                return $key !== $this->refused && parent::deleteItem($key);
            }

            public function deleteItems(array $keys): bool
            {
                $free = array_diff($keys, [$this->refused]);

                return parent::deleteItems($free) && $free === $keys;
            }
        };
        $front->refused = $key;

        return [$front, static function () use ($front): void {
            $front->refused = null;
        }];
    }

    private function key(string $suffix = 'k'): string
    {
        return 'conformance_' . $suffix . '_' . uniqid('', true);
    }
}
