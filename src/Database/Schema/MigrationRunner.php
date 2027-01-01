<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Schema;

use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\Contract\VersionTrackerInterface;
use Middag\Framework\Exception\MiddagPersistenceException;

/**
 * Abstract cross-platform migration runner.
 *
 * Orchestrates install and upgrade operations for MIDDAG schema descriptors.
 * Platform adapters subclass this and provide the DDL adapter + version
 * tracking implementation.
 *
 * Usage pattern:
 *   1. Adapter subclass binds a SchemaBuilderAdapterInterface implementation.
 *   2. SchemaBuilder loads descriptors from db/schema/.
 *   3. install() creates all tables not yet present.
 *   4. upgrade(oldVersion) detects and applies schema changes since oldVersion.
 *
 * An application with no host calls upgradeTo(version), which runs the two and
 * records the version at the end. In Moodle the host records it, and nothing
 * here does.
 *
 * @api
 */
abstract class MigrationRunner
{
    public function __construct(
        protected readonly SchemaBuilder $builder,
        protected readonly SchemaBuilderAdapterInterface $adapter,
        protected readonly VersionTrackerInterface $tracker,
    ) {}

    /**
     * Install all tables described in the SchemaBuilder that do not yet exist.
     *
     * Idempotent — safe to call on an already-installed database.
     *
     * @throws MiddagPersistenceException on DDL failure, and before any DDL when an index or a key uses `columns`
     */
    public function install(): void
    {
        $this->checkDescriptors();

        foreach ($this->builder->all() as $descriptor) {
            $table = $descriptor['name'];

            if (!$this->adapter->tableExists($table)) {
                $this->adapter->createTable($descriptor);
            }
        }
    }

    /**
     * Upgrade schema from the given version to the current state.
     *
     * The base implementation adds columns and indexes that exist in
     * descriptors but are absent from the live schema. It is additive and
     * idempotent: it never drops or alters an existing column or index. An
     * index counts as present when the live table has any index over the same
     * ordered column set, whatever its name. Subclasses may override for more
     * complex upgrade logic (e.g. renames).
     *
     * @param int $oldVersion the previously installed version number
     *
     * @throws MiddagPersistenceException on DDL failure, and before any DDL when an index or a key uses `columns`
     */
    public function upgrade(int $oldVersion): void
    {
        $this->checkDescriptors();

        foreach ($this->builder->all() as $descriptor) {
            $table = $descriptor['name'];

            if (!$this->adapter->tableExists($table)) {
                $this->adapter->createTable($descriptor);

                continue;
            }

            foreach ($descriptor['columns'] ?? [] as $column) {
                if (!$this->adapter->columnExists($table, $column['name'])) {
                    $this->adapter->addColumn($table, $column);
                }
            }

            $this->addMissingIndexes($table, $descriptor['indexes'] ?? []);
        }

        $this->onUpgrade($oldVersion);
    }

    /**
     * Bring the schema to a version and record it, for an application with no
     * host: install(), then upgrade() from the version that is recorded.
     *
     * The version is recorded only after everything ended well. A run that died
     * halfway leaves the old one, so the next run does it again: both steps skip
     * what is already there, and the code of onUpgrade() has to be safe to
     * repeat. With this version, or a later one, already recorded, nothing runs.
     *
     * @param int $version the version that the descriptors describe
     *
     * @throws MiddagPersistenceException on DDL failure, and before any DDL when an index or a key uses `columns`
     */
    public function upgradeTo(int $version): void
    {
        $installed = $this->getInstalledVersion();

        if ($installed >= $version) {
            return;
        }

        $this->install();
        $this->upgrade($installed);
        $this->setInstalledVersion($version);
    }

    /**
     * Return the current schema version managed by this runner.
     */
    public function getInstalledVersion(): int
    {
        return $this->tracker->getVersion();
    }

    /**
     * Persist the newly applied version so future runs know the current state.
     * After {@see self::upgradeTo()} it is already recorded, and to record the
     * same one again changes nothing.
     *
     * @param int $version the version that was just applied
     */
    public function setInstalledVersion(int $version): void
    {
        $this->tracker->setVersion($version);
    }

    /**
     * Override point for platform-specific upgrade steps at a given version.
     *
     * Called at the end of upgrade() after the base column-sync pass.
     *
     * @param int $oldVersion the version before this upgrade began
     */
    protected function onUpgrade(int $oldVersion): void {}

    /**
     * Every descriptor is read before the first change of a table, so a wrong one
     * leaves no database halfway.
     */
    private function checkDescriptors(): void
    {
        foreach ($this->builder->all() as $descriptor) {
            DescriptorFields::check($descriptor);
        }
    }

    /**
     * Add the descriptor indexes that have no live index over the same ordered
     * column set.
     *
     * @param list<array<string, mixed>> $indexes index descriptors of the table
     */
    private function addMissingIndexes(string $table, array $indexes): void
    {
        foreach ($indexes as $index) {
            $columns = DescriptorFields::ofIndex($index, $table);

            if (!$this->adapter->indexExistsOnColumns($table, $columns)) {
                $this->adapter->addIndex($table, $index);
            }
        }
    }
}
