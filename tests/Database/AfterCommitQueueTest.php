<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database;

use Closure;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Database\Internal\DbalTransactionConnectionAdapter;
use Middag\Framework\Database\Internal\DbalTransactionManager;
use Middag\Framework\Tests\Conformance\TransactionManagerDefaultsTest;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/**
 * What the conformance kit cannot ask of every host: what the log says, and a
 * transaction opened on the native connection. The rest is in
 * {@see TransactionManagerDefaultsTest}.
 *
 * @internal
 */
#[CoversClass(AfterCommitQueue::class)]
#[CoversClass(DbalTransactionManager::class)]
#[CoversClass(DbalTransactionConnectionAdapter::class)]
final class AfterCommitQueueTest extends TestCase
{
    /** @var list<array{string, mixed}> */
    private array $log = [];

    #[Test]
    public function aWorkThatFailsIsToldToTheLogWithItsException(): void
    {
        $queue = $this->queue();
        $failure = new RuntimeException('the wall is closed');
        $ran = false;

        $queue->open();
        $queue->add(static fn (): never => throw $failure);
        $queue->add(static function () use (&$ran): void {
            $ran = true;
        });
        $queue->commit();

        self::assertTrue($ran);
        self::assertCount(1, $this->log);
        self::assertSame($failure, $this->log[0][1]);
    }

    /**
     * What the others count on runs before them, whoever asked first.
     */
    #[Test]
    public function whatTheOthersCountOnRunsBeforeThem(): void
    {
        $queue = $this->queue();
        $steps = [];
        $step = static function (string $name) use (&$steps): Closure {
            return static function () use ($name, &$steps): void {
                $steps[] = $name;
            };
        };

        $queue->open();
        $queue->add(function () use ($queue, $step, &$steps): void {
            $steps[] = 'job';
            $queue->open();
            $queue->add($step('job of the job'));
            $queue->addFirst($step('clearing of the job'));
            $queue->commit();
        });
        $queue->open();
        $queue->add($step('inner job'));
        $queue->addFirst($step('inner clearing'));
        $queue->commit();
        $queue->addFirst($step('clearing'));
        $queue->commit();
        $queue->addFirst($step('with nothing open'));

        self::assertSame(['inner clearing', 'clearing', 'job', 'clearing of the job', 'inner job', 'job of the job', 'with nothing open'], $steps);
    }

    /** Nobody knows which value is the right one, so the cache lets go of the one it has. */
    #[Test]
    public function anUnknownEndClearsTheCacheAndRunsNoWork(): void
    {
        $queue = $this->queue();
        $steps = [];

        $queue->open();
        $queue->add($this->step('job', $steps));
        $queue->add($this->step('other job', $steps));
        $queue->addFirst($this->step('clearing', $steps));
        $queue->addFirst(static fn (): never => throw new RuntimeException('the cache is away'));
        $queue->addFirst(function () use ($queue, &$steps): void {
            $steps[] = 'other clearing';
            $queue->add($this->step('asked for by a clearing', $steps));
        });
        $queue->endUnknown();

        self::assertSame(['clearing', 'other clearing', 'asked for by a clearing'], $steps);
        self::assertFalse($queue->isOpen());
        self::assertCount(2, $this->log, 'One line for the works, and one for the clearing that failed.');
        self::assertSame(['A work asked for after the commit does not run: nobody knows whether the transaction was saved.', null], $this->log[0]);
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('endsAround')]
    public function afterAnUnknownEndTheCacheIsClearedHoweverTheOnesAroundEnd(string $end, array $expected): void
    {
        $queue = $this->queue();
        $steps = [];

        $queue->open();
        $queue->add($this->step('job', $steps));
        $queue->addFirst($this->step('clearing', $steps));
        $queue->open();
        $queue->open();
        $queue->add($this->step('inner job', $steps));
        $queue->addFirst($this->step('inner clearing', $steps));
        $queue->endUnknown();
        $queue->{$end}();
        self::assertSame([], $steps, 'Nothing runs while a boundary is open.');
        $queue->{$end}();

        self::assertSame($expected, $steps);
        self::assertFalse($queue->isOpen());
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function endsAround(): iterable
    {
        yield 'committed' => ['commit', ['inner clearing', 'clearing', 'job']];

        yield 'undone' => ['rollback', ['inner clearing']];

        yield 'unknown too' => ['endUnknown', ['inner clearing', 'clearing']];
    }

    #[Test]
    public function anEndWithNothingOpenDoesNothing(): void
    {
        $queue = $this->queue();
        $queue->endUnknown();
        $queue->rollback();
        $queue->commit();
        $queue->open();
        $queue->endUnknown();

        self::assertFalse($queue->isOpen());
        self::assertSame([], $this->log, 'No work was lost, so there is nothing to say.');
    }

    /** A host inside a transaction of other code runs them once more, after that one. */
    #[Test]
    public function theClearingsOfABoundaryAreKnownBeforeItsEndAndTheSameOneRunsOnce(): void
    {
        $queue = $this->queue();
        $ran = [];
        $clear = static function (string $name) use (&$ran): Closure {
            return static function () use ($name, &$ran): void {
                $ran[] = $name;
            };
        };
        self::assertSame([], $queue->clearings(), 'nothing is open');

        $queue->open();
        $queue->addFirst($clear('prices'), 'prices');
        $queue->addFirst($clear('prices'), 'prices');
        $queue->addFirst($clear('no name'));
        $queue->addFirst($clear('no name'));
        $queue->add($clear('a work'));
        $queue->open();
        $queue->addFirst($clear('names'), 'names');
        self::assertSame(['names'], array_keys($queue->clearings()), 'only of the innermost one');
        $queue->endUnknown();
        $queue->open();
        $queue->addFirst($clear('prices'), 'prices');
        $queue->addFirst($clear('undone'), 'undone');
        $queue->rollback();

        $known = $queue->clearings();
        self::assertSame(['names', 'prices', 0, 1], array_keys($known), 'the one whose end is not known is there, and the undone one is not');
        self::assertSame([], $ran, 'to ask runs nothing');
        $queue->commit();
        self::assertSame(['names', 'prices', 'no name', 'no name', 'a work'], $ran);

        array_map(static function (callable $work): void { $work(); }, $known);
        self::assertSame(['names', 'prices', 'no name', 'no name'], \array_slice($ran, 5), 'and each can run again');
        self::assertSame([], $queue->clearings());
    }

    #[Test]
    public function theQueueKeepsServingAfterAWorkFailed(): void
    {
        $queue = $this->queue();
        $steps = [];

        $queue->add(static fn (): never => throw new RuntimeException('first'));
        $queue->add(static function () use (&$steps): void {
            $steps[] = 'second';
        });

        self::assertSame(['second'], $steps);
        self::assertFalse($queue->isOpen());
    }

    #[Test]
    public function theWorkOfACallIsInsideWithNoBoundaryOpenAlsoWhenItFails(): void
    {
        $queue = $this->queue();
        self::assertFalse($queue->isInside());

        self::assertSame('ab', $queue->during(static function (string $a, string $b) use ($queue): string {
            self::assertTrue($queue->isInside());
            self::assertFalse($queue->isOpen());
            $queue->during(static fn (): bool => true);
            self::assertTrue($queue->isInside());

            return $a . $b;
        }, 'a', 'b'));
        self::assertFalse($queue->isInside());

        try {
            $queue->during(static fn (): never => throw new RuntimeException('x'));
        } catch (RuntimeException) {
        }

        self::assertFalse($queue->isInside());

        $queue->open();
        self::assertTrue($queue->isInside());
        $queue->rollback();
        self::assertFalse($queue->isInside());
    }

    #[Test]
    public function inATransactionOpenedOnTheNativeConnectionTheWorkDoesNotRunAndTheLogSaysIt(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $queue = $this->queue();
        $manager = new DbalTransactionManager($connection, new DbalTransactionConnectionAdapter($connection, $queue), $queue);
        $pdo = $connection->getNativeConnection();
        self::assertInstanceOf(PDO::class, $pdo);
        $ran = 0;
        $work = static function () use (&$ran): void {
            ++$ran;
        };

        $pdo->beginTransaction();
        $manager->afterCommit($work);
        $pdo->commit();

        self::assertSame(0, $ran);
        self::assertCount(1, $this->log);
        self::assertStringContainsString('does not run', $this->log[0][0]);

        $manager->executeAtomic(static function () use ($connection, $manager, $work): void {
            $connection->beginTransaction();
            $manager->afterCommit($work);
            $connection->commit();
        });

        self::assertSame(0, $ran);
        self::assertCount(2, $this->log);
    }

    /**
     * @param list<string> $steps
     */
    private function step(string $name, array &$steps): Closure
    {
        return static function () use ($name, &$steps): void {
            $steps[] = $name;
        };
    }

    private function queue(): AfterCommitQueue
    {
        return new AfterCommitQueue(new class($this->log) extends AbstractLogger {
            /**
             * @param list<array{string, mixed}> $log
             */
            public function __construct(private array &$log) {}

            /**
             * @param mixed[] $context
             */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->log[] = [(string) $message, $context['exception'] ?? null];
            }
        });
    }
}
