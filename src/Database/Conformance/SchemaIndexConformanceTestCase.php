<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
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

    /**
     * The new name is there, the old one left, and the migration that stopped after that
     * runs again. A host that gives its own names has one index over those columns, and
     * no other name to give it: there, to drop it again does nothing.
     */
    #[Test]
    final public function toGiveAnIndexAnotherNameRunsAgain(): void
    {
        $this->withATable(function (SchemaBuilderAdapterInterface $adapter, string $table): void {
            $hasTheNewName = !$this->hostNamesTheIndexes();

            if ($hasTheNewName) {
                $adapter->addIndex($table, ['name' => 'kit_new_state', 'fields' => ['state']]);
            }

            $adapter->dropIndex($table, 'kit_state', ['state']);
            $adapter->dropIndex($table, 'kit_state', ['state']);
            $this->assertSame($hasTheNewName, $adapter->indexExistsOnColumns($table, ['state']), 'The index of the new name stays.');
            $this->assertTrue($adapter->indexExistsOnColumns($table, ['owner', 'state']), 'The other index stays.');

            $adapter->dropIndex($table, 'kit_new_state', ['state']);
            $this->assertFalse($adapter->indexExistsOnColumns($table, ['state']));
        });
    }

    /** With the name of one index and the columns of another, one of the two is wrong. */
    #[Test]
    final public function theNameOfOneIndexWithTheColumnsOfAnotherDropsNoneByMistake(): void
    {
        $this->withATable(function (SchemaBuilderAdapterInterface $adapter, string $table): void {
            $refused = false;

            try {
                $adapter->dropIndex($table, 'kit_state', ['owner', 'state']);
            } catch (MiddagPersistenceException) {
                $refused = true;
            }

            $this->assertTrue($adapter->indexExistsOnColumns($table, ['state']), 'The columns say another index.');
            $this->assertSame(!$this->hostNamesTheIndexes(), $refused);
            $this->assertSame($refused, $adapter->indexExistsOnColumns($table, ['owner', 'state']));
        });
    }

    /**
     * Whether the host gives its own names to the indexes, as Moodle does. Then the
     * adapter finds an index only by its columns, and cannot check the name.
     */
    protected function hostNamesTheIndexes(): bool
    {
        return false;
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
