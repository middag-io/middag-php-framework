<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Schedule;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\Symfony;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class ScheduleCasesTest extends CaseTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
    }

    protected static function set(): string
    {
        return 'schedule';
    }

    protected static function known(): array
    {
        // The worker of symfony/messenger empties the transport before the work from 8.1, and the transport gives the
        // turn back when it is emptied. On 7.4 it takes one message at a time.
        if (!Symfony::isAtLeast('8.1')) {
            return [];
        }

        $reason = 'With symfony/messenger 8.1 or newer, the turn ends before the work begins, so a second run starts beside the first, by the clock or by hand. With 7.4 the case passes.';

        return [
            't06' => new Known(Outcome::Fails, $reason, [3 => ['started', 'skipped']]),
            't07' => new Known(Outcome::Fails, $reason, [3 => ['skipped'], 4 => ['skipped']]),
            't08' => new Known(Outcome::Fails, $reason, [3 => ['skipped']]),
            't09' => new Known(Outcome::Fails, $reason, [5 => ['skipped']]),
            't19' => new Known(Outcome::Fails, $reason, [3 => ['started', 'code']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): ScheduleAdapter
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');

        return new ScheduleAdapter($this->project->directory);
    }
}
