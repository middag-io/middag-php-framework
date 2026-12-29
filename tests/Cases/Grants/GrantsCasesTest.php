<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Grants;

use Middag\Framework\Tests\Cases\CaseSet;
use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;
use PHPUnit\Framework\Attributes\Test;

/** @internal */
final class GrantsCasesTest extends CaseTestCase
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

    #[Test]
    public function theAnswerSaysWhy(): void
    {
        $adapter = new GrantsAdapter(CaseSet::named('grants')->suite, $this->project->directory);

        self::assertSame(['status' => 409, 'code' => 'conflict', 'why' => 'It is published, and is not written any more.'], $adapter->open(['thing' => 'd3', 'action' => 'doc.write']));
    }

    protected static function set(): string
    {
        return 'grants';
    }

    protected static function elsewhere(): array
    {
        // Who has which role, and until when, is of a host.
        return ['g23' => []];
    }

    protected static function known(): array
    {
        return [
            'g17' => new Known(Outcome::NotHere, 'The condition is of the application, in the action and in the list. The library gives the 409 to the refusal of a rule, and step 2 looks at it. Nobody runs steps 1, 3 and 4, where the application would answer to itself.', notRun: [1, 3, 4]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): GrantsAdapter
    {
        return new GrantsAdapter($suite, $this->project->directory);
    }
}
