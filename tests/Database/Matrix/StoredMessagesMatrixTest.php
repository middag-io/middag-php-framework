<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Matrix;

use Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Tests\Privacy\Support\MessageStore;
use PHPUnit\Framework\Attributes\Test;

/**
 * The personal data kit against the messages that failed, on a real server.
 *
 * @internal
 */
final class StoredMessagesMatrixTest extends PersonalDataPlaceConformanceTestCase
{
    private MessageStore $store;

    protected function setUp(): void
    {
        $connection = MatrixConnection::dbal();
        $connection->executeStatement('DROP TABLE IF EXISTS ' . MessageStore::TABLE);
        $this->store = new MessageStore($connection);
    }

    protected function tearDown(): void
    {
        if (MatrixConnection::dsn() !== null) {
            $this->store->connection->executeStatement('DROP TABLE IF EXISTS ' . MessageStore::TABLE);
            $this->store->connection->close();
        }
    }

    #[Test]
    public function beforeTheFirstMessageThereIsNoTableAndNothingToSay(): void
    {
        self::assertTrue($this->store->place()->erase(1007)->nothingToErase());
        self::assertSame(1, (int) $this->store->connection->fetchOne('SELECT 1'), 'the connection goes on');
    }

    #[Test]
    public function aMessageThatAWorkerIsRepeatingIsKept(): void
    {
        $this->store->put(1007);
        self::assertCount(1, [...$this->store->transport('failed')->get()]);

        self::assertSame(['retrying' => 1], $this->store->place()->erase(1007)->kept);
        self::assertSame(1, $this->store->count());
    }

    protected function createPlace(): PersonalDataPlaceInterface
    {
        return $this->store->place();
    }

    protected function person(): int
    {
        return 1007;
    }

    protected function anotherPerson(): int
    {
        return 1008;
    }

    protected function personWithNoData(): int
    {
        return 1009;
    }

    protected function store(int|string $person): string
    {
        return $this->store->put($person, sender: 3);
    }
}
