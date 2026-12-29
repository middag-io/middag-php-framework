<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Database;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class DatabaseCasesTest extends CaseTestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    protected static function set(): string
    {
        return 'database';
    }

    protected static function paths(): array
    {
        return [DatabaseAdapter::APPLICATION, DatabaseAdapter::CONNECTION];
    }

    protected static function known(): array
    {
        return [
            'd09' => new Known(Outcome::NotHere, 'The library says how many rows changed. To compare, and the code of the wrong count, are of the application.', [1 => ['code']]),
            'd12 connection' => new Known(Outcome::NotHere, 'Nobody runs the mail here: this adapter has no work for after the commit, and who writes sends it. The write is checked.', [2 => ['called']]),
            'd13 connection' => new Known(Outcome::NotHere, 'Nobody runs the mail here: this adapter has no work for after the commit, and who writes sends it. That the write is undone is checked.', [1 => ['called']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): DatabaseAdapter
    {
        return new DatabaseAdapter($suite, $case, $path, $this->project->directory);
    }
}
