<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Log;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class LogCasesTest extends CaseTestCase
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
        return 'log';
    }

    protected static function paths(): array
    {
        return [LogAdapter::APPLICATION, LogAdapter::CHANNEL];
    }

    protected static function known(): array
    {
        return [
            'l29' => new Known(Outcome::Fails, 'The trace is right, and no field replaces it. The fields with its names stay in the line, beside it.', [1 => ['fields']]),
            'l30' => new Known(Outcome::Missing, 'A module has no way to declare such a field. The application gives the name and the shape to the redactor, for the whole log: see l08 and l28.', [1 => ['fields']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): LogAdapter
    {
        return new LogAdapter($suite, $path, $this->project);
    }
}
