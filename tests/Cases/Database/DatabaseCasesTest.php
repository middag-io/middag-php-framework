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
        $known = [
            'd09' => new Known(Outcome::NotHere, 'The library says how many rows changed. To compare, and the code of the wrong count, are of the application.', [1 => ['code']]),
            'd12 connection' => new Known(Outcome::NotHere, 'Nobody runs the mail here: this adapter has no work for after the commit, and who writes sends it. The write is checked.', [2 => ['called']]),
            'd13 connection' => new Known(Outcome::NotHere, 'Nobody runs the mail here: this adapter has no work for after the commit, and who writes sends it. That the write is undone is checked.', [1 => ['called']]),
            'd03 connection' => new Known(Outcome::Fails, 'This adapter refuses a transaction inside another, with an error of PDO, and the refusal does not end the outer one. Nothing stays.', [2 => ['code']]),
            'd04 connection' => new Known(Outcome::Fails, 'This adapter refuses a transaction inside another, and the refusal does not end the outer one. The code catches it, and the rest is saved.', [2 => ['result', 'code'], 3 => ['state'], 4 => ['missing']]),
            'd24 connection' => new Known(Outcome::Fails, 'This adapter refuses a transaction inside another, and the refusal does not end the outer one. The code catches it, and the rest is saved.', [2 => ['result', 'code'], 3 => ['state']]),
        ];

        // From PHP 8.4, PDO asks SQLite if the transaction is still open. A database server says it on any PHP.
        if (PHP_VERSION_ID < 80400 && (getenv('DATABASE_SERVER') ?: '') === '') {
            $known['d06'] = new Known(Outcome::Fails, 'Only on PHP 8.3 with SQLite: PDO does not see that the database ended the transaction. The error is the one of the commit, and what came after the end is written.', [2 => ['code'], 4 => ['missing']]);
            $known['d07'] = new Known(Outcome::Fails, 'Only on PHP 8.3 with SQLite: PDO does not see that the database ended the transaction. The error is the one of the commit, and nothing is written.', [2 => ['code']]);
        }

        return $known;
    }

    protected function adapter(array $suite, array $case, string $path): DatabaseAdapter
    {
        return new DatabaseAdapter($suite, $case, $path, $this->project->directory);
    }
}
