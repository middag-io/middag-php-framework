<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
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
            'u03' => new Known(Outcome::NotHere, 'The browser draws the page, or loads it again. The library writes the version in the page.'),
            'u04' => new Known(Outcome::NotHere, 'The browser draws each block. The library sends a block of any type.'),
            'u05' => new Known(Outcome::NotHere, 'The browser draws each block, and it is there that one breaks.'),
            'u06' => new Known(Outcome::NotHere, 'The browser knows if it waits, received nothing or has a filter on, and says it.'),
            'u10' => new Known(Outcome::NotHere, 'The browser decides what opens.'),
            'u12' => new Known(Outcome::NotHere, 'The browser compares the address with the site that it is in.'),
            'u13' => new Known(Outcome::NotHere, 'The browser opens it, by the list that the page carries.'),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): ScreensAdapter
    {
        return new ScreensAdapter($this->project);
    }
}
