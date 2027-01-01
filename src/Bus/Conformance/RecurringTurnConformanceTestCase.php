<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Conformance;

use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The conformance kit of the turn of a recurring command
 * ({@see RecurringTurnInterface}): one run of each declaration at a time.
 *
 * The hook {@see self::whileAnotherProcessRuns()} needs a second holder of the
 * real lock, such as another connection to the database. A second object in the
 * same process often shares the lock of the first, and proves nothing.
 *
 * @api
 */
abstract class RecurringTurnConformanceTestCase extends TestCase
{
    #[Test]
    final public function theWorkRunsAndTheTurnComesBack(): void
    {
        $runs = 0;
        $work = static function () use (&$runs): void {
            ++$runs;
        };
        $turn = $this->createTurn();

        self::assertTrue($turn->run($this->declaration('a'), $work));
        self::assertTrue($turn->run($this->declaration('a'), $work));
        self::assertSame(2, $runs);
    }

    #[Test]
    final public function theWorkDoesNotRunOverAnotherRun(): void
    {
        $ran = false;
        $answer = null;

        $this->whileAnotherProcessRuns($this->declaration('a'), function () use (&$ran, &$answer): void {
            $answer = $this->createTurn()->run($this->declaration('a'), static function () use (&$ran): void {
                $ran = true;
            });
        });

        self::assertFalse($answer, 'the answer says that another run has the turn');
        self::assertFalse($ran);
    }

    #[Test]
    final public function anotherDeclarationOfTheSameCommandHasItsOwnTurn(): void
    {
        $answer = null;

        $this->whileAnotherProcessRuns($this->declaration('a'), function () use (&$answer): void {
            $answer = $this->createTurn()->run($this->declaration('b'), static function (): void {});
        });

        self::assertTrue($answer);
    }

    #[Test]
    final public function aRunThatFailsGivesTheTurnBackAndKeepsItsFailure(): void
    {
        $failure = new RuntimeException('the work failed');
        $caught = null;

        try {
            $this->createTurn()->run($this->declaration('a'), static fn (): never => throw $failure);
        } catch (RuntimeException $runtimeException) {
            $caught = $runtimeException;
        }

        self::assertSame($failure, $caught);

        $ran = false;
        $this->whileAnotherProcessRuns($this->declaration('a'), static function () use (&$ran): void {
            $ran = true;
        });

        self::assertTrue($ran, 'another process can take the turn after the failure');
    }

    /**
     * The turn under test, as the host's composition builds it.
     */
    abstract protected function createTurn(): RecurringTurnInterface;

    /**
     * Takes the turn of `$declaration` as another process does, calls
     * `$meanwhile`, and gives the turn back. It fails the test when that other
     * process cannot take the turn.
     *
     * @param callable(): void $meanwhile
     */
    abstract protected function whileAnotherProcessRuns(RecurringCommandDeclaration $declaration, callable $meanwhile): void;

    private function declaration(string $value): RecurringCommandDeclaration
    {
        return new RecurringCommandDeclaration(ConformanceCommand::class, 'default', RecurrenceKind::Cron, cron: '0 3 * * *', arguments: ['value' => $value]);
    }
}
