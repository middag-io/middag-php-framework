<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Closure;
use Middag\Framework\Cache\Conformance\CacheAdapterConformanceTestCase;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Tests\Cache\Support\RemotePool;
use Middag\Framework\Tests\Cache\Support\RemoteStore;
use Psr\Clock\ClockInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;

/**
 * A host adapter that never persists, because each instance has its own
 * memory, and that the host binds with nothing in front of it.
 *
 * @internal
 */
final class CacheAdapterViolation extends CacheAdapterConformanceTestCase implements ViolatesTheKit
{
    private RemoteStore $store;

    public static function brokenClauses(): array
    {
        return [
            'aValueSavedThroughOneInstanceIsReadThroughAnother',
            'aBackendThatFailedIsNotAskedForAWhile',
            'whatWasClearedWhileTheBackendWasDownDoesNotComeBack',
            'aClearingThatIsRefusedStopsNoOtherAndIsTriedAgain',
            'aValueOfATransactionThatWasUndoneNeverEnters',
            'aClearingInsideATransactionWaitsForItsCommit',
        ];
    }

    protected function createAdapter(): AdapterInterface
    {
        $this->store = new RemoteStore();

        return new RemotePool($this->store);
    }

    protected function createPool(AdapterInterface $adapter, ClockInterface $clock, AfterCommitQueue $transaction): AdapterInterface
    {
        return $adapter;
    }

    protected function breakBackend(): Closure
    {
        $this->store->up = false;

        return function (): void {
            $this->store->up = true;
        };
    }
}
