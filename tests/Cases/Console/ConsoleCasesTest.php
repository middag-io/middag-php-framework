<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Console;

use Middag\Framework\Tests\Cases\CaseSet;
use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;
use PHPUnit\Framework\Attributes\Test;

/** @internal */
final class ConsoleCasesTest extends CaseTestCase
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

    /** The question that is dangerous with nobody there is the one whose default is a yes. */
    #[Test]
    public function withNoTerminalAQuestionWhoseDefaultIsYesIsANo(): void
    {
        $adapter = new ConsoleAdapter(CaseSet::named('console')->suite, $this->project->directory);

        self::assertSame(0, $adapter->run(['args' => ['orders:erase', 'north'], 'default' => 'yes'])['erased']);
        self::assertSame(2, $adapter->run(['args' => ['orders:erase', 'north'], 'default' => 'yes', 'terminal' => true, 'answer' => ''])['erased']);
    }

    protected static function set(): string
    {
        return 'console';
    }

    protected static function known(): array
    {
        return [
            'c04' => new Known(Outcome::Missing, 'Nothing is erased: with no terminal, the console answers no to the question, and the command ends as it does for any no, with 0. A refusal with its own code, and with the name of the option, is written by each command.'),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): ConsoleAdapter
    {
        return new ConsoleAdapter($suite, $this->project->directory);
    }
}
