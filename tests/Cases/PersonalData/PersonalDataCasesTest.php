<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\PersonalData;

use Middag\Framework\Tests\Cases\CaseTestCase;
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
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): PersonalDataAdapter
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');

        return new PersonalDataAdapter($suite, $this->project->directory);
    }
}
