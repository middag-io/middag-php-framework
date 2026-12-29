<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\DatabaseRows;

use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class DatabaseRowsCasesTest extends CaseTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        Model::resetSlot();
        $this->project?->remove();
    }

    protected static function set(): string
    {
        return 'database-rows';
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): DatabaseRowsAdapter
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');

        return new DatabaseRowsAdapter($suite, $this->project->directory);
    }
}
