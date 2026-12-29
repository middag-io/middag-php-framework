<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Validation;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class ValidationCasesTest extends CaseTestCase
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
        return 'validation';
    }

    protected static function known(): array
    {
        return [
            'v04' => new Known(Outcome::Missing, 'An object read by `#[MapRequestPayload]` leaves an unknown field out, and nobody is told. A form can ask for the refusal: it is in f12 of `forms`.', [1 => ['ok', 'errors'], 2 => ['ok', 'errors']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): ValidationAdapter
    {
        return new ValidationAdapter($this->project);
    }
}
