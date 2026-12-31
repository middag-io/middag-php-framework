<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use RuntimeException;

/**
 * An adapter that drops by the name alone, whatever the columns that were said, and
 * that fails for an index that does not exist.
 *
 * @internal
 */
final readonly class StrictIndexAdapter implements SchemaBuilderAdapterInterface
{
    public function __construct(private SchemaBuilderAdapterInterface $inner) {}

    public function createTable(array $descriptor): void
    {
        $this->inner->createTable($descriptor);
    }

    public function dropTable(string $tableName): void
    {
        $this->inner->dropTable($tableName);
    }

    public function addColumn(string $tableName, array $column): void
    {
        $this->inner->addColumn($tableName, $column);
    }

    public function dropColumn(string $tableName, string $columnName): void
    {
        $this->inner->dropColumn($tableName, $columnName);
    }

    public function addIndex(string $tableName, array $index): void
    {
        $this->inner->addIndex($tableName, $index);
    }

    public function dropIndex(string $tableName, string $indexName, array $fields = []): void
    {
        if ($fields !== [] && !$this->inner->indexExistsOnColumns($tableName, $fields)) {
            throw new RuntimeException('The index does not exist.');
        }

        $covers = ['kit_state' => ['state'], 'kit_owner_state' => ['owner', 'state']];
        $this->inner->dropIndex($tableName, $indexName, $covers[$indexName] ?? $fields);
    }

    public function tableExists(string $tableName): bool
    {
        return $this->inner->tableExists($tableName);
    }

    public function columnExists(string $tableName, string $columnName): bool
    {
        return $this->inner->columnExists($tableName, $columnName);
    }

    public function indexExistsOnColumns(string $tableName, array $columns): bool
    {
        return $this->inner->indexExistsOnColumns($tableName, $columns);
    }
}
