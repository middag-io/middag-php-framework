<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Line;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class LineCasesTest extends CaseTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
    }

    protected static function set(): string
    {
        return 'line';
    }

    protected static function known(): array
    {
        return [
            'w10' => new Known(Outcome::Fails, 'A longer time that is asked for is the time. A shorter one is too: 5 seconds in the place of 30.', [2 => ['seconds']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): LineAdapter
    {
        $this->project = TemporaryProject::from(__DIR__ . '/../Queue/App');

        return new LineAdapter($this->project->directory);
    }
}
