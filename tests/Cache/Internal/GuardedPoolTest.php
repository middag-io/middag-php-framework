<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cache\Internal;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Cache\Internal\FailureListener;
use Middag\Framework\Cache\Internal\FailureMark;
use Middag\Framework\Cache\Internal\FailurePause;
use Middag\Framework\Cache\Internal\GuardedPool;
use Middag\Framework\Cache\Internal\OpenTransaction;
use Middag\Framework\Cache\Internal\TagAwareGuardedPool;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Tests\Cache\Support\RemotePool;
use Middag\Framework\Tests\Cache\Support\RemoteStore;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Cache\InvalidArgumentException as InvalidKey;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface as Psr16;
use RuntimeException;
use Stringable;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Cache\CacheInterface as CacheContract;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * What a reading and a clearing do when the pool is off or full, and inside a
 * transaction.
 *
 * @internal
 */
#[CoversClass(GuardedPool::class)]
#[CoversClass(TagAwareGuardedPool::class)]
#[CoversClass(FailurePause::class)]
#[CoversClass(FailureMark::class)]
#[CoversClass(FailureListener::class)]
#[CoversClass(OpenTransaction::class)]
#[CoversClass(CacheBindings::class)]
final class GuardedPoolTest extends TestCase
{
    private MockClock $clock;

    private RemoteStore $store;

    private RemotePool $bound;

    private GuardedPool $pool;

    /** The transactions that the library opened. */
    private AfterCommitQueue $transaction;

    /** What the source says now. */
    private string $source = 'History';

    /** @var list<string> */
    private array $directories = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-01-01 00:00:00');
        $this->store = new RemoteStore($this->clock);
        $this->bound = new RemotePool($this->store);
        $this->transaction = new AfterCommitQueue(new NullLogger());
        $this->pool = GuardedPool::over($this->bound, new FailurePause(30, $this->clock), new OpenTransaction(fn (): AfterCommitQueue => $this->transaction));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directories);
    }

    #[Test]
    public function withThePoolDownTheAnswerIsRight(): void
    {
        self::assertSame(['History', 'source'], $this->read());
        $this->store->up = false;
        self::assertSame(['History', 'source'], $this->read());

        $this->write('Art');
        self::assertSame(['Art', 'source'], $this->read());
    }

    #[Test]
    public function whileItIsDownNotEveryReadingWaitsForIt(): void
    {
        $this->store->up = false;

        for ($i = 0; $i < 50; ++$i) {
            self::assertSame(['History', 'source'], $this->read());
        }

        self::assertSame(1, $this->store->asked);

        $this->clock->sleep(31);
        $this->store->up = true;
        self::assertSame(['History', 'source'], $this->read());
        self::assertSame(['History', 'cache'], $this->read());
    }

    #[Test]
    public function itDoesNotComeBackWithAValueFromBeforeItWentDown(): void
    {
        $this->read();
        $this->store->up = false;
        $this->write('Art');
        $this->clock->sleep(31);
        $this->store->up = true;

        self::assertSame(['Art', 'source'], $this->read());
        self::assertSame(['Art', 'cache'], $this->read());
    }

    #[Test]
    public function aPoolThatIsStillDownAfterThePauseKeepsWhatIsToBeCleared(): void
    {
        $this->read();
        $this->store->up = false;
        $this->write('Art');
        $this->clock->sleep(31);
        self::assertSame(['Art', 'source'], $this->read());
        $asked = $this->store->asked;
        self::assertSame(['Art', 'source'], $this->read());
        self::assertSame($asked, $this->store->asked, 'The second pause did not begin.');

        $this->store->up = true;
        $this->clock->sleep(31);
        self::assertSame(['Art', 'source'], $this->read());
    }

    #[Test]
    public function aPoolThatIsFullStillAnswersWhatItHas(): void
    {
        $this->read();
        $this->store->full = true;

        self::assertSame('other', $this->pool->get('other', static fn (): string => 'other'));
        self::assertSame('other', $this->pool->get('other', static fn (): string => 'other'));
        self::assertFalse($this->pool->save($this->pool->getItem('third')->set('x')));
        self::assertSame(['History', 'cache'], $this->read(), 'A value that did not fit began a pause.');
    }

    #[Test]
    public function aWriteFindsOutThatThePoolIsDown(): void
    {
        $item = $this->pool->getItem('k')->set('x');
        $this->store->up = false;
        self::assertFalse($this->pool->save($item));
        $asked = $this->store->asked;

        self::assertFalse($this->pool->save($item));
        self::assertFalse($this->pool->saveDeferred($item));
        self::assertFalse($this->pool->commit());
        self::assertSame($asked, $this->store->asked);
    }

    #[Test]
    public function everyReadingCountsAsAbsentDuringThePause(): void
    {
        $this->read();
        $this->store->up = false;
        $this->pool->hasItem('course');
        $this->store->up = true;

        self::assertFalse($this->pool->hasItem('course'));
        self::assertFalse($this->pool->getItem('course')->isHit());

        foreach ($this->pool->getItems(['course', 'other']) as $key => $item) {
            self::assertSame($key, $item->getKey());
            self::assertFalse($item->isHit());
        }

        $this->expectException(InvalidKey::class);
        $this->pool->getItem('not{valid}');
    }

    #[Test]
    public function clearingEverythingWaitsForThePoolToo(): void
    {
        $this->read();
        $this->store->up = false;
        self::assertFalse($this->pool->clear());
        $this->store->up = true;
        $this->clock->sleep(31);

        self::assertSame(['History', 'source'], $this->read());
    }

    #[Test]
    public function aPartOfThePoolSharesThePauseAndClearsItsOwnKeys(): void
    {
        $part = $this->pool->withSubNamespace('part');
        $part->save($part->getItem('course')->set('Old'));
        $this->pool->save($this->pool->getItem('course')->set('Whole'));

        $this->store->up = false;
        $part->deleteItem('course');
        $asked = $this->store->asked;
        self::assertFalse($this->pool->hasItem('course'));
        self::assertSame($asked, $this->store->asked);
        unset($part);

        $this->store->up = true;
        $this->clock->sleep(31);
        self::assertSame('Whole', $this->pool->getItem('course')->get());
        self::assertFalse($this->pool->withSubNamespace('part')->hasItem('course'));
    }

    #[Test]
    public function anEntryThatCannotBeReadBeginsNoPause(): void
    {
        $this->read();
        $this->store->set('broken', 'O:9:"NotAClass":0:{}', 0);

        self::assertFalse($this->pool->getItem('broken')->isHit());
        self::assertSame(['History', 'cache'], $this->read());
        self::assertSame('new', $this->pool->get('broken', static fn (): string => 'new'));
        self::assertSame('new', $this->pool->getItem('broken')->get());
    }

    #[Test]
    public function theLoggerOfThePoolStillHearsTheFailure(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->messages[] = $level . ': ' . $message;
            }
        };
        $this->bound->setLogger($logger);
        $pool = GuardedPool::over($this->bound, new FailurePause(30, $this->clock));
        $this->store->up = false;
        $pool->getItem('k');

        self::assertSame(['warning: Failed to fetch key "{key}": connection refused'], $logger->messages);
    }

    #[Test]
    public function aValueThatWasUndoneNeverEnters(): void
    {
        $this->read();
        $this->transaction->open();
        $this->write('Art');
        self::assertSame(['Art', 'source'], $this->read());
        $this->transaction->rollback();
        $this->source = 'History';

        self::assertSame(['History', 'cache'], $this->read());
    }

    #[Test]
    public function insideTheTransactionTheCodeSeesWhatItWrote(): void
    {
        $this->read();
        $this->transaction->open();
        $this->write('Art');
        self::assertSame(['Art', 'source'], $this->read());
        self::assertSame(['Art', 'source'], $this->read());
        $this->transaction->commit();

        self::assertSame(['Art', 'source'], $this->read());
        self::assertSame(['Art', 'cache'], $this->read());
    }

    #[Test]
    public function theEntryLeavesAfterTheCommitAndNotBefore(): void
    {
        $this->read();
        $other = GuardedPool::over(new RemotePool($this->store), new FailurePause(30, $this->clock));
        $this->transaction->open();
        $this->transaction->open();
        $this->write('Art');
        $this->transaction->commit();
        self::assertSame('History', $other->getItem('course')->get());
        $this->transaction->commit();

        self::assertFalse($other->hasItem('course'));
        self::assertSame(['Art', 'source'], $this->read());
    }

    #[Test]
    public function whatWasNotClearedEndsWithItsLifetime(): void
    {
        $this->read();
        // The process died between the commit and the clearing.
        $this->source = 'Art';
        self::assertSame(['History', 'cache'], $this->read());

        $this->clock->sleep(301);
        self::assertSame(['Art', 'source'], $this->read());
    }

    #[Test]
    public function aSlowReadingThatStoresAfterTheClearingEndsWithItsLifetime(): void
    {
        $slow = $this->pool->getItem('course')->set('History')->expiresAfter(300);
        $this->write('Art');
        $this->pool->save($slow);
        self::assertSame(['History', 'cache'], $this->read());

        $this->clock->sleep(301);
        self::assertSame(['Art', 'source'], $this->read());
    }

    #[Test]
    public function insideATransactionThePoolIsNotAsked(): void
    {
        $this->read();
        $asked = $this->store->asked;
        $this->transaction->open();

        self::assertFalse($this->pool->hasItem('course'));
        self::assertFalse($this->pool->getItem('course')->isHit());
        self::assertSame(['course'], array_keys([...$this->pool->getItems(['course'])]));
        self::assertTrue($this->pool->saveDeferred($this->pool->getItem('other')->set('x')));
        self::assertTrue($this->pool->commit());
        self::assertTrue($this->pool->clear());
        self::assertSame($asked, $this->store->asked);

        $this->transaction->rollback();
        self::assertSame(['History', 'cache'], $this->read());
    }

    #[Test]
    public function aValueReplacedInsideATransactionLeavesWithTheCommit(): void
    {
        $this->read();
        $this->transaction->open();
        self::assertTrue($this->pool->save($this->pool->getItem('course')->set('Art')));
        $this->transaction->commit();

        self::assertFalse($this->pool->hasItem('course'), 'The value from before the transaction is still served.');
    }

    /**
     * The job was asked for before the value changed: it still reads the new one.
     */
    #[Test]
    public function aWorkAfterTheCommitDoesNotReadTheValueOfBefore(): void
    {
        $this->read();
        $seen = null;

        $this->transaction->open();
        $this->transaction->add(function () use (&$seen): void {
            $seen = $this->read()[0];
        });
        $this->write('Geography');
        $this->transaction->commit();

        self::assertSame('Geography', $seen);
    }

    #[Test]
    public function aWorkAfterTheCommitUsesTheCache(): void
    {
        $this->transaction->open();
        $this->transaction->add(function (): void {
            $this->read();
        });
        $this->transaction->commit();

        self::assertSame(['History', 'cache'], $this->read());
    }

    #[Test]
    public function aRefusedClearingIsTriedAgainByAWriteAndNeverByAReading(): void
    {
        $this->keep(['held', 'free']);
        $this->store->held = ['held'];
        self::assertFalse($this->pool->deleteItem('held'));
        self::assertTrue($this->pool->deleteItem('free'));
        self::assertTrue($this->pool->hasItem('held'));
        // Symfony sends a deletion that answers false once more, alone.
        self::assertSame(2, $this->store->waits);

        $this->clock->sleep(31);
        $this->pool->getItem('held');
        $this->pool->getItems(['held', 'free']);
        $this->pool->get('a miss', static fn (): string => 'x');
        self::assertSame(2, $this->store->waits, 'A reading waited for the row.');

        $this->keep(['free']);
        $this->keep(['free']);
        self::assertSame(4, $this->store->waits, 'One try in each round.');

        $this->store->held = [];
        $this->clock->sleep(31);
        $this->keep(['free']);
        self::assertFalse($this->pool->hasItem('held'));
        self::assertTrue($this->pool->hasItem('free'));
    }

    /** With many held, each round waits for one, and each one has its turn. */
    #[Test]
    public function aRoundWaitsOnceAndNoClearingWaitsForEver(): void
    {
        $this->keep(['a', 'b', 'c']);
        $this->store->held = ['a', 'b', 'c'];

        foreach (['a', 'b', 'c', 'a'] as $key) {
            $this->pool->deleteItem($key);
        }

        self::assertSame(8, $this->store->waits);
        $this->store->held = ['a', 'b'];

        foreach ([10, 12] as $waits) {
            $this->clock->sleep(31);
            $this->pool->deleteItem('another');
            self::assertSame($waits, $this->store->waits);
        }

        $this->clock->sleep(31);
        $this->pool->deleteItem('another');
        self::assertFalse($this->pool->hasItem('c'));
    }

    /**
     * @param Closure(self): mixed $write
     */
    #[Test]
    #[DataProvider('writes')]
    public function aNewValueTakesTheRefusedClearingAway(Closure $write): void
    {
        $this->keep(['held', 'free']);
        $this->store->held = ['held'];
        self::assertFalse($this->pool->deleteItems(['free', 'held']));
        $this->store->held = [];
        $write($this);
        $this->clock->sleep(31);
        $this->pool->deleteItem('another');

        self::assertSame('new', $this->pool->getItem('held')->get());
    }

    /** @return iterable<string, array{Closure(self): mixed}> */
    public static function writes(): iterable
    {
        yield 'save()' => [static fn (self $test): bool => $test->pool->save($test->pool->getItem('held')->set('new'))];

        yield 'commit()' => [static function (self $test): void {
            $test->pool->saveDeferred($test->pool->getItem('held')->set('new'));
            $test->pool->commit();
        }];

        yield 'get()' => [static fn (self $test): mixed => $test->pool->get('held', static fn (): string => 'new', INF)];
    }

    #[Test]
    public function aValueThatWasNotKeptLeavesTheRefusedClearing(): void
    {
        $this->keep(['held']);
        $this->store->held = ['held'];
        $this->pool->deleteItem('held');
        $this->store->held = [];
        $this->store->full = true;
        self::assertFalse($this->pool->save($this->pool->getItem('held')->set('new')));
        self::assertSame('new', $this->pool->get('held', static fn (): string => 'new', INF));
        $this->pool->saveDeferred($this->pool->getItem('held')->set('new'));
        self::assertFalse($this->pool->commit());
        $this->clock->sleep(31);
        $this->pool->deleteItem('another');

        self::assertFalse($this->pool->hasItem('held'));
    }

    /** The same key in another part of the pool is another entry. */
    #[Test]
    public function aNewValueInAnotherPartLeavesTheRefusedClearing(): void
    {
        $part = $this->pool->withSubNamespace('part');
        self::assertTrue($part->save($part->getItem('held')->set('value')));
        $this->store->held = ['held'];
        self::assertFalse($part->deleteItem('held'));
        $this->store->held = [];
        $this->keep(['held']);
        $this->clock->sleep(31);
        $this->pool->deleteItem('another');

        self::assertFalse($part->hasItem('held'));
        self::assertTrue($this->pool->hasItem('held'));
    }

    /** What waits for commit() in the pool is not written by the commit() of a part. */
    #[Test]
    public function aPartDoesNotAnswerForWhatIsDeferredInThePool(): void
    {
        $name = 'held';
        $this->pool->saveDeferred($this->pool->getItem($name)->set('deferred'));
        $part = $this->pool->withSubNamespace('part');
        self::assertTrue($part->save($part->getItem($name)->set('value')));
        $this->store->held = [$name];
        self::assertFalse($part->deleteItem($name));
        $this->store->held = [];
        $part->commit();
        $this->clock->sleep(31);
        $this->pool->deleteItem('another');

        self::assertFalse($part->hasItem($name));
    }

    #[Test]
    public function aValueThatTheCallbackDoesNotStoreLeavesTheRefusedClearing(): void
    {
        $this->keep(['held']);
        $this->store->held = ['held'];
        $this->pool->deleteItem('held');
        $this->store->held = [];
        $this->pool->get('held', static function (ItemInterface $item, bool &$save): string {
            $save = false;

            return 'new';
        }, INF);
        $this->clock->sleep(31);
        $this->pool->deleteItem('another');

        self::assertFalse($this->pool->hasItem('held'));
    }

    /** A value that was refused before, of another key, says nothing of this one. */
    #[Test]
    public function aNewValueCountsAlsoAfterAnotherOneThatWasNotKept(): void
    {
        $this->keep(['held']);
        $this->store->held = ['held'];
        $this->pool->deleteItem('held');
        $this->store->held = [];
        $this->store->full = true;
        // Symfony writes it when it is read, and nobody asks whether it was kept.
        $this->pool->saveDeferred($this->pool->getItem('too big')->set('x'));
        $this->pool->getItem('too big');
        $this->store->full = false;
        $this->pool->get('held', static fn (): string => 'new', INF);
        $this->clock->sleep(31);
        $this->pool->deleteItem('another');

        self::assertSame('new', $this->pool->getItem('held')->get());
    }

    #[Test]
    public function aPoolThatPausesEndsTheRound(): void
    {
        $pause = new FailurePause(30, $this->clock);
        $tried = [];

        foreach (['first', 'second'] as $id) {
            $pause->keepRefused($id, static function () use ($pause, $id, &$tried): bool {
                $tried[] = $id;
                $pause->failed();

                return true;
            });
        }

        $this->clock->sleep(31);
        $pause->tryRefused();
        self::assertSame(['first'], $tried);
    }

    #[Test]
    public function aFullListStillTakesTheSameClearingAgain(): void
    {
        $pause = new FailurePause(30, $this->clock);
        $ran = [];

        for ($i = 0; $i < 10_000; ++$i) {
            $pause->keepRefused('key ' . $i, static fn (): bool => true);
        }

        $pause->keepRefused('key 0', static function () use (&$ran): bool {
            $ran[] = 'the last one';

            return true;
        });
        $this->clock->sleep(31);
        $pause->tryRefused();
        self::assertSame(['the last one'], $ran);
    }

    /** A clearing of the whole pool has no key, and is tried again too. */
    #[Test]
    public function aRefusedClearingOfEverythingIsTriedAgain(): void
    {
        $this->keep(['held', 'free']);
        $this->store->held = ['held'];
        self::assertFalse($this->pool->clear());
        $this->keep(['free']);
        self::assertTrue($this->pool->deleteItem('free'));
        self::assertTrue($this->pool->hasItem('held'));
        $this->store->held = [];
        $this->clock->sleep(31);
        $this->pool->deleteItem('another');

        self::assertFalse($this->pool->hasItem('held'));
    }

    #[Test]
    public function aPoolThatFailsWhileItTriesAgainPausesAndForgetsNothing(): void
    {
        $this->keep(['held']);
        $this->store->held = ['held'];
        $this->pool->deleteItem('held');
        $this->store->held = [];
        $this->clock->sleep(31);
        $this->store->up = false;
        $this->pool->deleteItem('another');
        $this->store->up = true;
        self::assertFalse($this->pool->hasItem('held'), 'It is paused.');
        $this->clock->sleep(31);
        $this->pool->deleteItem('another');
        $this->clock->sleep(31);
        $this->pool->deleteItem('another');

        self::assertFalse($this->pool->hasItem('held'));
    }

    /** What was cleared while the pool was down may be refused when it comes back. */
    #[Test]
    public function aClearingOfAPauseThatIsRefusedLaterIsNotForgotten(): void
    {
        $this->keep(['held']);
        $this->store->up = false;
        $this->pool->deleteItem('held');
        $this->store->up = true;
        $this->store->held = ['held'];
        $this->clock->sleep(31);
        self::assertTrue($this->pool->hasItem('held'));
        $this->store->held = [];
        $this->clock->sleep(31);
        $this->pool->deleteItem('another');

        self::assertFalse($this->pool->hasItem('held'));
    }

    #[Test]
    public function theRefusedClearingsHaveALimitAndNoPauseDoesNotTryInEachWrite(): void
    {
        $pause = new FailurePause(0, $this->clock);
        $tried = 0;
        $refuse = static function () use (&$tried): bool {
            ++$tried;

            return true;
        };

        for ($i = 0; $i < 10_002; ++$i) {
            $pause->keepRefused('key ' . $i, $refuse);
        }

        $pause->tryRefused();
        self::assertSame(0, $tried);
        $this->clock->sleep(31);
        $pause->tryRefused();
        self::assertSame(10_000, $tried);
    }

    /** A clearing that took the place of another one would be lost. */
    #[Test]
    public function twoDifferentClearingsNeverShareAName(): void
    {
        $this->transaction->open();
        $this->pool->withSubNamespace('a')->deleteItem('bc');
        $this->pool->withSubNamespace('ab')->deleteItem('c');
        $this->pool->withSubNamespace('a')->withSubNamespace('b')->deleteItem('c');
        $this->pool->withSubNamespace('a b')->deleteItem('c');
        $this->pool->withSubNamespace('a')->withSubNamespace('b c')->clear();
        $this->pool->withSubNamespace('a')->withSubNamespace('b')->withSubNamespace('c')->clear();
        $this->pool->withSubNamespace('a b')->withSubNamespace('c')->clear();
        $this->pool->withSubNamespace('a')->clear('b');
        $this->pool->clear('b');
        $this->pool->deleteItem('b');
        $this->pool->deleteItems(['a', 'b']);
        $this->pool->deleteItem('a b');

        self::assertCount(12, $this->transaction->clearings());
        $this->transaction->rollback();
    }

    /** It may be in a transaction that only the host can see. */
    #[Test]
    public function theHostIsToldOnceOfEachClearingWithNoBoundaryOpen(): void
    {
        $this->pool->deleteItem('nobody listens');
        $told = [];
        $this->transaction->whenCleared(static function (callable $work, string $name) use (&$told): void {
            $told[$name] = $work;
        });
        $this->read();
        $this->pool->deleteItems([]);
        self::assertSame([], $told, 'a read and nothing to clear tell nothing');

        $this->pool->deleteItem('history');
        $this->pool->deleteItem('history');
        $this->pool->save($this->pool->getItem('history')->set('old again'));
        self::assertCount(1, $told);
        array_map(static function (callable $work): void { $work(); }, $told);
        self::assertFalse($this->pool->hasItem('history'), 'it clears again');
        self::assertCount(1, $told, 'and that one is not told');

        $this->transaction->open();
        $this->pool->deleteItem('another');
        $this->transaction->commit();
        self::assertCount(1, $told, 'the one of a boundary is known by clearings()');
    }

    /** So a long transaction keeps one clearing for each thing, and two pools do not share one. */
    #[Test]
    public function theSameClearingIsKeptOnceForEachPool(): void
    {
        $other = GuardedPool::over(new ArrayAdapter(), transaction: new OpenTransaction(fn (): AfterCommitQueue => $this->transaction));
        $this->transaction->open();

        foreach ([1, 2] as $ignored) {
            $this->pool->deleteItem('a');
            $this->pool->withSubNamespace('sub')->deleteItem('a');
            $other->deleteItem('a');
        }

        self::assertCount(3, $this->transaction->clearings());
        $this->transaction->rollback();
    }

    #[Test]
    public function aClearingAfterTheCommitAlsoWaitsForAPoolThatIsDown(): void
    {
        $this->read();
        $this->transaction->open();
        $this->write('Art');
        $this->store->up = false;
        $this->transaction->commit();
        $this->store->up = true;
        $this->clock->sleep(31);

        self::assertSame(['Art', 'source'], $this->read());
    }

    #[Test]
    public function readingTheCacheDoesNotConnectToTheDatabase(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $open = new OpenTransaction(fn (): AfterCommitQueue => $this->transaction, static fn (): Connection => $connection);

        self::assertFalse($open->isOpen());
        self::assertFalse($connection->isConnected());
    }

    #[Test]
    public function aHostThatBindsItsQueueKeepsTheCacheOutOfItsTransaction(): void
    {
        $container = $this->container(null, true);
        $pool = $container->get(Psr16::class);
        self::assertInstanceOf(Psr16::class, $pool);
        $pool->set('k', 'old');

        $this->transaction->open();
        $pool->delete('k');
        self::assertNull($pool->get('k'));
        $this->transaction->rollback();

        self::assertSame('old', $pool->get('k'));
    }

    #[Test]
    public function whatThePoolThrowsReachesTheCaller(): void
    {
        $calls = 0;
        $pool = GuardedPool::over(new ArrayAdapter(), new FailurePause(30, $this->clock));

        for ($i = 0; $i < 2; ++$i) {
            try {
                $pool->get('k', static function () use (&$calls): never {
                    ++$calls;

                    throw new RuntimeException('the source is off');
                });
                self::fail('The failure of the source must reach the caller.');
            } catch (RuntimeException $runtimeException) {
                self::assertSame('the source is off', $runtimeException->getMessage());
            }
        }

        self::assertSame(2, $calls);
        $pool->save($pool->getItem('k')->set('v'));
        self::assertTrue($pool->hasItem('k'));
    }

    #[Test]
    public function aPoolWithTagsIsStillClearedByTag(): void
    {
        $pool = GuardedPool::over(new TagAwareAdapter(new ArrayAdapter()), new FailurePause(30, $this->clock));
        self::assertInstanceOf(TagAwareGuardedPool::class, $pool);

        $compute = static function (ItemInterface $item): string {
            $item->tag('courses');

            return 'value';
        };
        self::assertSame('value', $pool->get('k', $compute));
        self::assertTrue($pool->hasItem('k'));
        self::assertTrue($pool->invalidateTags(['courses']));
        self::assertFalse($pool->hasItem('k'));
    }

    #[Test]
    public function aPoolWithTagsThatIsDownIsNotAskedForAWhileEither(): void
    {
        $tags = new RemoteStore($this->clock);
        $pools = [
            'one pool' => new TagAwareAdapter(new RemotePool($this->store)),
            'a pool of the tags' => new TagAwareAdapter(new ArrayAdapter(), new RemotePool($tags)),
        ];

        foreach ($pools as $name => $bound) {
            $store = $name === 'one pool' ? $this->store : $tags;
            $pool = GuardedPool::over($bound, new FailurePause(30, $this->clock));
            $compute = static fn (ItemInterface $item): string => $item->tag('courses')->getKey();
            self::assertSame('kept', $pool->get('kept', $compute));

            $store->up = false;
            $pool->get('kept', $compute);
            $asked = $store->asked;

            for ($i = 0; $i < 20; ++$i) {
                self::assertSame('kept', $pool->get('kept', $compute), $name);
            }

            self::assertSame($asked, $store->asked, $name);
        }
    }

    #[Test]
    public function thePauseIsThirtySecondsAndTheApplicationMayChangeIt(): void
    {
        foreach ([[null, 30], [5, 5]] as [$given, $seconds]) {
            $this->store->up = true;
            $pool = $this->container($given)->get(Psr16::class);
            self::assertInstanceOf(Psr16::class, $pool);
            $pool->set('k', 'v');
            $this->store->up = false;
            self::assertNull($pool->get('k'));
            $this->store->up = true;

            $this->clock->sleep($seconds - 1);
            self::assertNull($pool->get('k'));
            $this->clock->sleep(1);
            self::assertSame('v', $pool->get('k'));
        }
    }

    #[Test]
    public function withNoPauseEveryReadingAsks(): void
    {
        $pool = $this->container(0)->get(CacheContract::class);
        self::assertInstanceOf(CacheContract::class, $pool);
        $this->store->up = false;
        $pool->get('k', static fn (): string => 'v');
        $asked = $this->store->asked;
        $pool->get('k', static fn (): string => 'v');

        self::assertGreaterThan($asked, $this->store->asked);
    }

    #[Test]
    public function anotherPageDoesNotAskAPoolThatFailed(): void
    {
        $directory = $this->directory();
        $this->store->up = false;
        $this->page($directory)->hasItem('course');
        $asked = $this->store->asked;

        // Each page has a container, a pool and a pause of its own.
        for ($page = 0; $page < 10; ++$page) {
            $pool = $this->page($directory);
            self::assertSame('v', $pool->get('course', static fn (): string => 'v'));
            self::assertFalse($pool->save($pool->getItem('course')->set('v')));
        }

        self::assertSame($asked, $this->store->asked);

        $this->store->up = true;
        $this->clock->sleep(31);
        $this->page($directory)->get('course', static fn (): string => 'v');
        self::assertTrue($this->page($directory)->hasItem('course'));
    }

    #[Test]
    public function anotherPageStillClearsInThePoolThatMayBeBack(): void
    {
        $directory = $this->directory();
        $this->read();
        $this->store->up = false;
        $this->page($directory)->hasItem('course');
        $this->store->up = true;

        // Nobody else knows that this page had to clear it.
        self::assertTrue($this->page($directory)->deleteItem('course'));
        $this->clock->sleep(31);
        self::assertFalse($this->page($directory)->hasItem('course'));
    }

    #[Test]
    public function aProcessThatLivesLongSeesTheFailureOfAnother(): void
    {
        $directory = $this->directory();
        $worker = $this->page($directory);
        $worker->hasItem('course');
        $this->clock->sleep(31);

        $this->store->up = false;
        $this->page($directory)->hasItem('course');
        $asked = $this->store->asked;
        $worker->hasItem('course');

        self::assertSame($asked, $this->store->asked);
    }

    #[Test]
    #[DataProvider('marksThatDoNotServe')]
    public function aMarkThatDoesNotServeStopsNothing(string $content): void
    {
        $directory = $this->directory();
        $this->store->up = false;
        $this->page($directory)->hasItem('course');
        $files = glob($directory . '/*') ?: [];
        self::assertCount(1, $files, 'One file, and nothing left behind.');
        file_put_contents($files[0], $content);

        $this->store->up = true;
        self::assertSame('v', $this->page($directory)->get('course', static fn (): string => 'v'));
        self::assertTrue($this->page($directory)->hasItem('course'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function marksThatDoNotServe(): iterable
    {
        yield 'empty' => [''];

        yield 'no number' => ['until later'];

        yield 'a time that ended' => ['1'];

        yield 'a time that no pause gives' => ['99999999999'];
    }

    #[Test]
    public function aMarkThatCannotBeWrittenStopsNothing(): void
    {
        $file = $this->directory();
        file_put_contents($file, 'not a directory');
        $this->store->up = false;

        for ($page = 0; $page < 2; ++$page) {
            $asked = $this->store->asked;
            $pool = $this->page($file . '/below');
            self::assertSame('v', $pool->get('course', static fn (): string => 'v'));
            self::assertSame($asked + 1, $this->store->asked, 'Each page finds the failure on its own.');
        }

        self::assertSame('not a directory', file_get_contents($file));
    }

    #[Test]
    public function aNegativePauseIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FailurePause(-1);
    }

    private function page(string $directory): GuardedPool
    {
        return GuardedPool::over(new RemotePool($this->store), new FailurePause(30, $this->clock, new FailureMark($directory)));
    }

    private function directory(): string
    {
        return $this->directories[] = sys_get_temp_dir() . '/cache-pause-test-' . uniqid('', true);
    }

    private function container(?int $seconds, bool $transactions = false): ContainerBuilder
    {
        $container = new ContainerBuilder();

        if ($seconds !== null) {
            $container->setParameter(CacheBindings::FAILURE_PAUSE_PARAMETER, $seconds);
        }

        $container->register(CacheBindings::SERVICE_ID, RemotePool::class)->setSynthetic(true);
        $container->register(ClockInterface::class, MockClock::class)->setSynthetic(true);

        if ($transactions) {
            $container->register(AfterCommitQueue::class, AfterCommitQueue::class)->setSynthetic(true);
        }

        CacheBindings::register($container, $this->directory());
        PublishForTestPass::publish($container, AdapterInterface::class, CacheContract::class, Psr16::class);
        $container->compile();
        $container->set(CacheBindings::SERVICE_ID, new RemotePool($this->store));
        $container->set(ClockInterface::class, $this->clock);

        if ($transactions) {
            $container->set(AfterCommitQueue::class, $this->transaction);
        }

        return $container;
    }

    /**
     * @return array{string, string} the value, and where it came from
     */
    private function read(): array
    {
        $from = 'cache';
        $value = $this->pool->get('course', function (ItemInterface $item) use (&$from): string {
            $from = 'source';
            $item->expiresAfter(300);

            return $this->source;
        }, 0.0);

        return [$value, $from];
    }

    private function write(string $value): void
    {
        $this->source = $value;
        $this->pool->delete('course');
    }

    /**
     * @param list<string> $keys
     */
    private function keep(array $keys): void
    {
        foreach ($keys as $key) {
            self::assertTrue($this->pool->save($this->pool->getItem($key)->set('value')));
        }
    }
}
