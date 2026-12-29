<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Forms;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class FormsCasesTest extends CaseTestCase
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
        return 'forms';
    }

    protected static function known(): array
    {
        return [
            'f07' => new Known(Outcome::Fails, 'Every error comes back, and what was typed too, without the password. Only the spaces are lost: a name with two spaces comes back empty, because the form keeps the text that it already trimmed.', [1 => ['kept']]),
            'c07' => new Known(Outcome::NotHere, 'Nobody runs it. The operator of a condition is an enum of `middag-io/ui`, so a condition with one that is not in the list cannot be written.', notRun: [1]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): FormsAdapter
    {
        return new FormsAdapter($suite, $this->project);
    }
}
