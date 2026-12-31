<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Conformance;

use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Exception\MiddagPersistenceException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The conformance kit of the indexes of a schema (FW-024): every host that changes
 * its tables through its own {@see SchemaBuilderAdapterInterface} extends this class
 * and supplies the adapter, over a real database of the host.
 *
 * Each clause creates one table with a unique name, and drops it at the end.
 *
 * @api
 */
abstract class SchemaIndexConformanceTestCase extends TestCase
{
    #[Test]
    final public function anIndexIsDroppedAndTheOtherOnesStay(): void
    {
        $this->withATable(function (SchemaBuilderAdapterInterface $adapter, string $table): void {
            $adapter->dropIndex($table, 'kit_state', ['state']);

            $this->assertFalse($adapter->indexExistsOnColumns($table, ['state']));
            $this->assertTrue($adapter->indexExistsOnColumns($table, ['owner', 'state']));
        });
    }

    #[Test]
    final public function toDropAnIndexThatDoesNotExistIsNotAnError(): void
    {
        $this->withATable(function (SchemaBuilderAdapterInterface $adapter, string $table): void {
            $adapter->dropIndex($table, 'kit_state', ['state']);
            $adapter->dropIndex($table, 'kit_state', ['state']);
            $adapter->dropIndex($table, 'kit_never', ['owner']);

            $this->assertTrue($adapter->indexExistsOnColumns($table, ['owner', 'state']));
        });
    }

    #[Test]
    final public function toDropAnIndexWithoutItsColumnsIsRefused(): void
    {
        $this->withATable(function (SchemaBuilderAdapterInterface $adapter, string $table): void {
            $refused = false;

            try {
                $adapter->dropIndex($table, 'kit_state', []);
            } catch (MiddagPersistenceException) {
                $refused = true;
            }

            $this->assertTrue($refused, 'An adapter that finds the index by its columns has nothing to look for.');
            $this->assertTrue($adapter->indexExistsOnColumns($table, ['state']));
        });
    }

    abstract protected function createAdapter(): SchemaBuilderAdapterInterface;

    /**
     * @param callable(SchemaBuilderAdapterInterface, string): void $clause
     */
    private function withATable(callable $clause): void
    {
        $adapter = $this->createAdapter();
        $table = 'mfw_kit_' . bin2hex(random_bytes(6));
        $adapter->createTable([
            'name' => $table,
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'sequence' => true],
                ['name' => 'owner', 'type' => 'int', 'notnull' => true],
                ['name' => 'state', 'type' => 'int', 'notnull' => true],
            ],
            'indexes' => [
                ['name' => 'kit_state', 'fields' => ['state']],
                ['name' => 'kit_owner_state', 'fields' => ['owner', 'state']],
            ],
        ]);

        try {
            $clause($adapter, $table);
        } finally {
            $adapter->dropTable($table);
        }
    }
}
