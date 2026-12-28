<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Bus\Conformance\RecurringTurnConformanceTestCase;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\Framework\Bus\Schedule\ScheduleTurns;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\PdoStore;

/**
 * @internal
 */
#[CoversClass(ScheduleTurns::class)]
final class RecurringTurnDefaultsTest extends RecurringTurnConformanceTestCase
{
    private ?PdoStore $store = null;

    protected function createTurn(): RecurringTurnInterface
    {
        $this->store ??= new PdoStore(new PDO('sqlite::memory:'));

        return new ScheduleTurns(new LockFactory($this->store), new ArrayAdapter(), new MockClock(), 'app');
    }

    protected function whileAnotherProcessRuns(RecurringCommandDeclaration $declaration, callable $meanwhile): void
    {
        // Each object asks the store with a key of its own, as each process does.
        self::assertTrue($this->createTurn()->run($declaration, static fn () => $meanwhile()));
    }
}
