<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Conformance;

use Closure;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * The transaction manager conformance kit (FW-024): every implementation of
 * {@see TransactionManagerInterface} extends this class, over a real database.
 *
 * `createManager()` returns the manager of a connection with no open
 * transaction; `save()` writes one name through that connection and `saved()`
 * reads back the names written since `createManager()`. `loggedFailures()` counts
 * what the log of that manager says about work that failed. An implementation over
 * a host that ends the transaction in its own way still answers with the first
 * failure, and not with the error of the host.
 *
 * @api
 */
abstract class TransactionManagerConformanceTestCase extends TestCase
{
    #[Test]
    final public function outsideATransactionTheWorkRunsNow(): void
    {
        $ran = 0;
        $this->createManager()->afterCommit(static function () use (&$ran): void {
            ++$ran;
        });

        $this->assertSame(1, $ran);
    }

    #[Test]
    final public function theWorkRunsAfterTheOutermostCommitInTheOrderOfRegistration(): void
    {
        $manager = $this->createManager();
        $steps = [];

        $result = $manager->executeAtomic(function () use ($manager, &$steps): string {
            $manager->afterCommit($this->step($steps, 'first'));
            $manager->executeAtomic(function () use ($manager, &$steps): void {
                $this->save('inner');
                $manager->afterCommit($this->step($steps, 'second'));
            });
            $manager->afterCommit($this->step($steps, 'third'));
            $steps[] = 'end of the operation';

            return 'result';
        });

        $this->assertSame('result', $result);
        $this->assertSame(['end of the operation', 'first', 'second', 'third'], $steps);
        $this->assertSame(['inner'], $this->saved());
    }

    #[Test]
    final public function whatWasUndoneNeverRuns(): void
    {
        $manager = $this->createManager();
        $steps = [];
        $failure = new RuntimeException('undone');
        $operation = function () use ($manager, &$steps, $failure): void {
            $this->save('undone');
            $manager->afterCommit($this->step($steps, 'lost'));

            throw $failure;
        };

        $this->assertSame($failure, $manager->executeGraceful($operation));

        $thrown = null;

        try {
            $manager->executeAtomic($operation);
        } catch (RuntimeException $runtimeException) {
            $thrown = $runtimeException;
        }

        $this->assertSame($failure, $thrown);

        $manager->executeAtomic(function () use ($manager, &$steps): void {
            $manager->afterCommit($this->step($steps, 'kept'));
        });

        $this->assertSame(['kept'], $steps);
        $this->assertSame([], $this->saved());
    }

    #[Test]
    final public function anInnerPartThatFailedEndsTheWholeTransactionAlsoWhenCaught(): void
    {
        $this->assertTheInnerFailureEndsEverything(static function (): void {});
    }

    #[Test]
    final public function whatIsWrittenAfterACaughtFailureIsNotSavedEither(): void
    {
        $this->assertTheInnerFailureEndsEverything(function (): void {
            // A host may refuse this write. The caller still gets the first failure.
            $this->save('after the failure');
        });
    }

    #[Test]
    final public function anInnerPartThatEndedWellIsUndoneWithTheOuterOne(): void
    {
        $manager = $this->createManager();
        $steps = [];
        $failure = new RuntimeException('the outer part');

        $this->assertSame($failure, $manager->executeGraceful(function () use ($manager, &$steps, $failure): never {
            $manager->executeAtomic(function () use ($manager, &$steps): void {
                $this->save('inner');
                $manager->afterCommit($this->step($steps, 'inner'));
            });

            throw $failure;
        }));

        $this->assertSame([], $steps);
        $this->assertSame([], $this->saved());
    }

    #[Test]
    final public function workAskedByAWorkGoesToTheEnd(): void
    {
        $manager = $this->createManager();
        $steps = [];

        $manager->executeAtomic(function () use ($manager, &$steps): void {
            $manager->afterCommit(function () use ($manager, &$steps): void {
                $steps[] = 'first';
                $manager->afterCommit($this->step($steps, 'third'));
                $manager->executeAtomic(function () use ($manager, &$steps): void {
                    $this->save('by a work');
                    $manager->afterCommit($this->step($steps, 'fourth'));
                });
            });
            $manager->afterCommit($this->step($steps, 'second'));
        });

        $this->assertSame(['first', 'second', 'third', 'fourth'], $steps);
        $this->assertSame(['by a work'], $this->saved());
    }

    #[Test]
    final public function aWorkThatFailsStopsNoOtherAndUndoesNothing(): void
    {
        $manager = $this->createManager();
        $steps = [];

        $result = $manager->executeAtomic(function () use ($manager, &$steps): string {
            $this->save('kept');
            $manager->afterCommit(static fn (): never => throw new RuntimeException('a work'));
            $manager->afterCommit($this->step($steps, 'next'));

            return 'result';
        });

        $this->assertSame('result', $result);
        $this->assertSame(['next'], $steps);
        $this->assertSame(['kept'], $this->saved());
    }

    #[Test]
    final public function aWorkThatFailsIsToldToTheLog(): void
    {
        $manager = $this->createManager();

        $manager->executeAtomic(static function () use ($manager): void {
            $manager->afterCommit(static function (): void {});
        });
        $this->assertSame(0, $this->loggedFailures(), 'Work that ends well is no failure.');

        $manager->executeAtomic(static function () use ($manager): void {
            $manager->afterCommit(static fn (): never => throw new RuntimeException('a work'));
        });
        $this->assertSame(1, $this->loggedFailures(), 'Nothing is thrown, so the log is the only place that says it.');
    }

    #[Test]
    final public function aWorkThatFailsOutsideATransactionIsToldToTheLogAndNotThrown(): void
    {
        $manager = $this->createManager();
        $steps = [];
        $thrown = null;

        try {
            $manager->afterCommit(static fn (): never => throw new RuntimeException('a work'));
        } catch (Throwable $throwable) {
            $thrown = $throwable;
        }

        $this->assertNull($thrown, 'The caller does not depend on whether a transaction is open.');
        $this->assertSame(1, $this->loggedFailures());

        $manager->afterCommit($this->step($steps, 'next'));
        $this->assertSame(['next'], $steps);
    }

    #[Test]
    final public function theTransactionOfTheConnectionKeepsTheSameList(): void
    {
        $manager = $this->createManager();
        $steps = [];

        $this->inATransactionOfTheConnection(function () use ($manager, &$steps): void {
            $manager->afterCommit($this->step($steps, 'after'));
            $steps[] = 'end of the operation';
        });

        $this->assertSame(['end of the operation', 'after'], $steps);
    }

    #[Test]
    final public function inATransactionOpenedOutsideTheWorkDoesNotRun(): void
    {
        $manager = $this->createManager();
        $close = $this->openATransactionOutside();

        if (!$close instanceof Closure) {
            $this->markTestSkipped('This host does not let the library see a transaction opened outside it.');
        }

        $steps = [];

        try {
            $manager->afterCommit($this->step($steps, 'alone'));
            $manager->executeAtomic(function () use ($manager, &$steps): void {
                $manager->afterCommit($this->step($steps, 'inside ours'));
            });
        } finally {
            $close();
        }

        $this->assertSame([], $steps);
        $manager->afterCommit($this->step($steps, 'later'));
        $this->assertSame(['later'], $steps);
    }

    /**
     * The manager of a connection with no open transaction.
     */
    abstract protected function createManager(): TransactionManagerInterface;

    /**
     * Write one name through the connection of the last manager created.
     */
    abstract protected function save(string $name): void;

    /**
     * The names that are in the database, in the order they were written.
     *
     * @return list<string>
     */
    abstract protected function saved(): array;

    /**
     * How many failures of work the log of the last manager created was told.
     * Give the manager a logger that keeps what it receives, and count the
     * records of an error.
     */
    abstract protected function loggedFailures(): int;

    /**
     * Run the operation in `transaction()` of the connection of the last
     * manager created, and not through the manager.
     */
    abstract protected function inATransactionOfTheConnection(callable $operation): void;

    /**
     * Open a transaction on the same connection without the library, and return
     * what ends it; null where the host does not let the library see one.
     */
    abstract protected function openATransactionOutside(): ?Closure;

    /**
     * @param Closure(): void $afterwards what the outer operation does after it caught the inner failure
     */
    private function assertTheInnerFailureEndsEverything(Closure $afterwards): void
    {
        $manager = $this->createManager();
        $steps = [];

        foreach (['executeAtomic', 'executeGraceful'] as $inner) {
            foreach (['executeAtomic', 'executeGraceful'] as $outer) {
                $failure = new RuntimeException('the inner part');
                $received = null;

                $operation = function () use ($manager, $inner, $failure, $afterwards, &$steps, &$received): void {
                    $this->save('before the inner part');
                    $manager->afterCommit($this->step($steps, 'outer'));

                    try {
                        $manager->{$inner}(function () use ($manager, $failure, &$steps): never {
                            $this->save('inner');
                            $manager->afterCommit($this->step($steps, 'inner'));

                            throw $failure;
                        });
                    } catch (Throwable $throwable) {
                        $received = $throwable;
                    }

                    $afterwards();
                };

                $answer = null;

                try {
                    $returned = $manager->{$outer}($operation);
                    $answer = $outer === 'executeGraceful' ? $returned : null;
                } catch (Throwable $throwable) {
                    $answer = $outer === 'executeAtomic' ? $throwable : null;
                }

                $this->assertSame($failure, $received, "The inner {$inner}() rethrows the same Throwable.");
                $this->assertSame($failure, $answer, "The outer {$outer}() answers with the first failure.");
                $this->assertSame([], $steps, 'No work runs after a commit that did not happen.');
                $this->assertSame([], $this->saved(), 'Nothing of the transaction stays.');
            }
        }

        // The next transaction has nothing of the one that failed.
        $manager->executeAtomic(function () use ($manager, &$steps): void {
            $this->save('next');
            $manager->afterCommit($this->step($steps, 'next'));
        });

        $this->assertSame(['next'], $steps);
        $this->assertSame(['next'], $this->saved());
    }

    /**
     * @param list<string> $steps
     *
     * @return Closure(): void
     */
    private function step(array &$steps, string $name): Closure
    {
        return static function () use (&$steps, $name): void {
            $steps[] = $name;
        };
    }
}
