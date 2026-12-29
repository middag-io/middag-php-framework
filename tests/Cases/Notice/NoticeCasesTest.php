<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Notice;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class NoticeCasesTest extends CaseTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
    }

    protected static function set(): string
    {
        return 'notice';
    }

    protected static function known(): array
    {
        return [
            'r04' => new Known(Outcome::NotHere, 'Nobody runs it: which senders there are, and what is answered to another one, is of the application. The library checks a signature with the secret that it receives.', notRun: [1]),
            'r17' => new Known(Outcome::NotHere, 'Nobody runs it: the library has no limit for the size of a body. The server, PHP or the application has it.', notRun: [1]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): NoticeAdapter
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');

        return new NoticeAdapter($suite, $this->project->directory);
    }
}
