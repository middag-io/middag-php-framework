<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Conformance;

use Middag\Framework\Bus\Contract\RecurringTurnStoreInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The conformance kit of the store of the turns of queued runs
 * ({@see RecurringTurnStoreInterface}).
 *
 * {@see self::createStore()} is called more than once in a test, and each answer
 * stands for another process: it reads what the others wrote.
 *
 * @api
 */
abstract class RecurringTurnStoreConformanceTestCase extends TestCase
{
    private const string ID = '0a1b2c3d';

    #[Test]
    final public function anotherProcessReadsWhatIsKept(): void
    {
        $value = '{"number":"0123456789abcdef","until":1798614000,"in":["async"]}';
        $store = $this->createStore();

        self::assertNull($store->get(self::ID));
        self::assertTrue($store->swap(self::ID, null, $value));
        self::assertSame($value, $store->get(self::ID));
        self::assertSame($value, $this->createStore()->get(self::ID));
        self::assertNull($store->get('0a1b2c3e'), 'each declaration has its own');
    }

    #[Test]
    final public function itChangesOnlyWhatItWasToldThatIsThere(): void
    {
        $one = $this->createStore();
        $two = $this->createStore();
        $one->get(self::ID);

        self::assertTrue($two->swap(self::ID, null, 'first'));
        self::assertFalse($one->swap(self::ID, null, 'second'), 'something is kept');
        self::assertFalse($one->swap(self::ID, 'other', 'second'));
        self::assertFalse($one->swap(self::ID, 'other', null));
        self::assertSame('first', $one->get(self::ID));

        self::assertTrue($one->swap(self::ID, 'first', 'second'));
        self::assertFalse($two->swap(self::ID, 'first', null), 'it is no longer the first');
        self::assertSame('second', $two->get(self::ID));
    }

    #[Test]
    final public function whatWasTakenOutIsGone(): void
    {
        $store = $this->createStore();
        $store->swap(self::ID, null, 'first');

        self::assertTrue($store->swap(self::ID, 'first', null));
        self::assertNull($store->get(self::ID));
        self::assertNull($this->createStore()->get(self::ID));
        self::assertFalse($store->swap(self::ID, 'first', null));
        self::assertTrue($this->createStore()->swap(self::ID, null, 'again'));
    }

    /**
     * The store under test, as the host's composition builds it, over an empty
     * place that stays the same during one test.
     */
    abstract protected function createStore(): RecurringTurnStoreInterface;
}
