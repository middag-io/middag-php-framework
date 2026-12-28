<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Cache\Conformance;

use Closure;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Contracts\Cache\CacheInterface as CacheContract;
use Symfony\Contracts\Cache\ItemInterface;
use Throwable;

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

    private function key(string $suffix = 'k'): string
    {
        return 'conformance_' . $suffix . '_' . uniqid('', true);
    }
}
