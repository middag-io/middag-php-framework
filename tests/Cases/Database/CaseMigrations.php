<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Database;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\Contract\VersionTrackerInterface;
use Middag\Framework\Database\Schema\MigrationRunner;
use Middag\Framework\Database\Schema\SchemaBuilder;

/**
 * The migrations of a case, over the runner of the library. The library compares
 * the tables with their description, so the steps that add are descriptions, and
 * the one that copies is in `onUpgrade()`, as a product writes it.
 */
final class CaseMigrations extends MigrationRunner
{
    /** Whether the library called the code of the application. */
    public bool $ran = false;

    /**
     * @param array<int, list<array<string, mixed>>> $migrations the steps of each version, in order
     * @param null|int                               $diesAfter  how many of the missing steps run before the process dies
     */
    public function __construct(SchemaBuilder $builder, SchemaBuilderAdapterInterface $adapter, VersionTrackerInterface $tracker, private readonly ConnectionAdapterInterface $connection, private readonly array $migrations, private readonly ?int $diesAfter)
    {
        parent::__construct($builder, $adapter, $tracker);
    }

    protected function onUpgrade(int $oldVersion): void
    {
        $this->ran = true;
        $steps = array_merge(...array_filter($this->migrations, static fn (int $version): bool => $version > $oldVersion, ARRAY_FILTER_USE_KEY));

        foreach ($steps as $index => $step) {
            if ($this->diesAfter !== null && $index >= $this->diesAfter) {
                throw new Refusal('died');
            }

            if ($step['do'] === 'copy') {
                $this->connection->execute("UPDATE {$step['table']} SET {$step['to']} = {$step['from']} WHERE {$step['to']} IS NULL");
            }
        }
    }
}
