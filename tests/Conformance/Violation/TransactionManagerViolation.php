<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Closure;
use Middag\Framework\Database\Conformance\TransactionManagerConformanceTestCase;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use PDO;

/**
 * A host whose work after the commit does not wait for it, and whose failure
 * reaches the caller and no log.
 *
 * @internal
 */
final class TransactionManagerViolation extends TransactionManagerConformanceTestCase implements ViolatesTheKit
{
    private PDO $pdo;

    private RunsAtOnceTransactionManager $manager;

    public static function brokenClauses(): array
    {
        return [
            'theWorkRunsAfterTheOutermostCommitInTheOrderOfRegistration',
            'whatWasUndoneNeverRuns',
            'anInnerPartThatFailedEndsTheWholeTransactionAlsoWhenCaught',
            'whatIsWrittenAfterACaughtFailureIsNotSavedEither',
            'anInnerPartThatEndedWellIsUndoneWithTheOuterOne',
            'workAskedByAWorkGoesToTheEnd',
            'aWorkThatFailsStopsNoOtherAndUndoesNothing',
            'aWorkThatFailsIsToldToTheLog',
            'aWorkThatFailsOutsideATransactionIsToldToTheLogAndNotThrown',
            'theTransactionOfTheConnectionKeepsTheSameList',
            'inATransactionOpenedOutsideTheWorkDoesNotRun',
        ];
    }

    protected function createManager(): TransactionManagerInterface
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->exec('CREATE TABLE names (id INTEGER PRIMARY KEY, name TEXT)');

        return $this->manager = new RunsAtOnceTransactionManager($this->pdo);
    }

    protected function save(string $name): void
    {
        $this->pdo->prepare('INSERT INTO names (name) VALUES (?)')->execute([$name]);
    }

    protected function saved(): array
    {
        $rows = $this->pdo->query('SELECT name FROM names ORDER BY id');

        return $rows === false ? [] : array_map(strval(...), array_values($rows->fetchAll(PDO::FETCH_COLUMN)));
    }

    protected function loggedFailures(): int
    {
        return 0;
    }

    protected function inATransactionOfTheConnection(callable $operation): void
    {
        $this->manager->executeAtomic($operation);
    }

    protected function openATransactionOutside(): Closure
    {
        $this->pdo->beginTransaction();

        return fn (): bool => $this->pdo->commit();
    }
}
