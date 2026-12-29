<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\PersonalData;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class PersonalDataCasesTest extends CaseTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
    }

    protected static function set(): string
    {
        return 'personal-data';
    }

    protected static function known(): array
    {
        return [
            'p07' => new Known(Outcome::NotHere, 'The library calls the place of the course, and the place decides what stays in the row. A screen decides what it shows of who left. Both are of the application, so nobody runs steps 2 and 3.', notRun: [2, 3]),
            'p08' => new Known(Outcome::NotHere, 'The library gives back the reason that the place said, and step 1 looks at it. The row that stays whole is of the place, which is of the application, so nobody runs step 2.', notRun: [2]),
            'p13' => new Known(Outcome::NotHere, 'The library calls every place again, and gives the numbers that they say. That a second time finds nothing is of each place, which is of the application, so nobody runs step 2.', notRun: [2]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): PersonalDataAdapter
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');

        return new PersonalDataAdapter($suite, $this->project->directory);
    }
}
