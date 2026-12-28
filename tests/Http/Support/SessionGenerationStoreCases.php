<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Http\Session\DatabaseSessionGenerationStore;
use PHPUnit\Framework\Attributes\Test;

/**
 * What {@see DatabaseSessionGenerationStore} promises on every engine. The
 * test case gives two connections to one database that holds the table.
 */
trait SessionGenerationStoreCases
{
    #[Test]
    public function aPersonNeverSeenIsInGenerationZero(): void
    {
        self::assertSame(0, (new DatabaseSessionGenerationStore($this->connection()))->current(7));
    }

    #[Test]
    public function advancingAnswersTheNewNumberAndTouchesNobodyElse(): void
    {
        $store = new DatabaseSessionGenerationStore($this->connection());
        $elsewhere = new DatabaseSessionGenerationStore($this->otherConnection());

        self::assertSame(1, $store->advance(7));
        self::assertSame(2, $elsewhere->advance(7));
        self::assertSame(2, $store->current(7));
        self::assertSame(0, $store->current(8));
    }

    #[Test]
    public function idsThatACollationReadsAsEqualAreDifferentPeople(): void
    {
        $store = new DatabaseSessionGenerationStore($this->connection());
        $store->advance('ana');

        self::assertSame(0, $store->current('ANA'));
        self::assertSame(0, $store->current('aná'));
        self::assertSame(0, $store->current('ana '));
        self::assertSame(1, $store->advance(str_repeat('a', 500)));
    }

    #[Test]
    public function anIntegerAndTheSameNumberAsAStringShareTheNumber(): void
    {
        $store = new DatabaseSessionGenerationStore($this->connection());

        self::assertSame(1, $store->advance(7));
        self::assertSame(1, $store->current('7'));
        self::assertSame(2, $store->advance('7'));
    }

    #[Test]
    public function twoAdvancesAtTheSameTimeTakeTwoNumbers(): void
    {
        $elsewhere = new DatabaseSessionGenerationStore($this->otherConnection());
        $between = [];

        // Another machine advances the same person between the read of this
        // call and its update, twice.
        $connection = $this->interleaved($this->connection(), static function () use ($elsewhere, &$between): void {
            if (count($between) < 2) {
                $between[] = $elsewhere->advance(7);
            }
        });

        $mine = (new DatabaseSessionGenerationStore($connection))->advance(7);

        self::assertSame([1, 2], $between);
        self::assertSame(3, $mine);
        self::assertSame(3, $elsewhere->current(7));
    }

    #[Test]
    public function itRunsInTheTransactionThatIsOpen(): void
    {
        $connection = $this->connection();
        $store = new DatabaseSessionGenerationStore($connection);

        self::assertSame(1, $connection->transaction(static fn (): int => $store->advance(7)));
        self::assertSame(1, $store->current(7));
    }

    abstract private function connection(): ConnectionAdapterInterface;

    abstract private function otherConnection(): ConnectionAdapterInterface;

    /**
     * The connection, with `$before` called before each UPDATE.
     *
     * @param callable(): void $before
     */
    private function interleaved(ConnectionAdapterInterface $inner, callable $before): ConnectionAdapterInterface
    {
        $connection = $this->createStub(ConnectionAdapterInterface::class);
        $connection->method('dialect')->willReturn($inner->dialect());
        $connection->method('fetch')->willReturnCallback($inner->fetch(...));
        $connection->method('execute')->willReturnCallback(static function (string $sql, array $params = []) use ($inner, $before): int {
            if (str_starts_with($sql, 'UPDATE')) {
                $before();
            }

            return $inner->execute($sql, $params);
        });

        return $connection;
    }
}
