<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Screens;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class ScreensCasesTest extends CaseTestCase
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
        return 'screens';
    }

    protected static function known(): array
    {
        return [
            'u03' => new Known(Outcome::NotHere, 'Nobody runs it: the browser draws the page, or loads it again. The library writes the version in the page.', notRun: [1, 2]),
            'u04' => new Known(Outcome::NotHere, 'Nobody runs it: the browser draws each block. The library sends a block of any type.', notRun: [1]),
            'u05' => new Known(Outcome::NotHere, 'Nobody runs it: the browser draws each block, and it is there that one breaks.', notRun: [1]),
            'u06' => new Known(Outcome::NotHere, 'Nobody runs it: the browser knows if it waits, received nothing or has a filter on, and says it.', notRun: [1, 2, 3, 4]),
            'u10' => new Known(Outcome::NotHere, 'The library refuses the address of a script and of data. It lets the one of step 7 through, and the browser decides. Nobody runs steps 1 and 2: the browser opens them.', [7 => ['opens']], [1, 2]),
            'u12' => new Known(Outcome::NotHere, 'The library lets each address through, and the browser compares it with the site that it is in. Nobody runs steps 1 and 2: the browser opens them.', [3 => ['opens'], 4 => ['opens'], 5 => ['opens']], [1, 2]),
            'u13' => new Known(Outcome::NotHere, 'The page carries the list of what may open, and the browser reads it: the library lets e-mail and telephone through, and refuses the address of a script. Nobody runs steps 3 and 4: the browser opens them.', [1 => ['opens'], 2 => ['opens'], 5 => ['opens']], [3, 4]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): ScreensAdapter
    {
        return new ScreensAdapter($this->project);
    }
}
