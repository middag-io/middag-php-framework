<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Database\Schema\SqliteSchemaBuilderAdapter;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\Framework\Http\Session\DatabaseSessionGenerationStore;
use Middag\Framework\Tests\Http\Support\SessionGenerationStoreCases;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(DatabaseSessionGenerationStore::class)]
final class DatabaseSessionGenerationStoreTest extends TestCase
{
    use SessionGenerationStoreCases;

    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'middag-generations-');
        $descriptor = (new SchemaBuilder())->registerClass(DatabaseSessionGenerationStore::class)->table(DatabaseSessionGenerationStore::TABLE);
        self::assertNotNull($descriptor);
        (new SqliteSchemaBuilderAdapter($this->connection()))->createTable($descriptor);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    #[Test]
    public function withoutTheTableItThrowsAndNeverAnswersZero(): void
    {
        $this->expectException(MiddagPersistenceException::class);

        (new DatabaseSessionGenerationStore(new PdoConnectionAdapter(new PDO('sqlite::memory:'))))->current(7);
    }

    private function connection(): ConnectionAdapterInterface
    {
        return new PdoConnectionAdapter(new PDO('sqlite:' . $this->file));
    }

    private function otherConnection(): ConnectionAdapterInterface
    {
        return $this->connection();
    }
}
