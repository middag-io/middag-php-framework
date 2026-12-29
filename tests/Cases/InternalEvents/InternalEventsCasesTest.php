<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\InternalEvents;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class InternalEventsCasesTest extends CaseTestCase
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
        return 'internal-events';
    }

    protected static function known(): array
    {
        return [
            's13' => new Known(Outcome::Missing, 'The value is the same. The library leaves no filter out, so it has nothing that says which ones were: what a filter returns is the value of the next one.', [1 => ['left_out']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): InternalEventsAdapter
    {
        return new InternalEventsAdapter($suite, $this->project->directory);
    }
}
