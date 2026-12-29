<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\PasswordHashing;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class PasswordHashingCasesTest extends CaseTestCase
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
        return 'password-hashing';
    }

    protected static function known(): array
    {
        return [
            'w12' => new Known(Outcome::NotHere, 'The library says that a row is old, with `needsRehash()`. The table of the accounts is of the application, and it is there that the row is changed when the person enters.', [6 => ['method']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): PasswordHashingAdapter
    {
        return new PasswordHashingAdapter($this->project->directory);
    }
}
