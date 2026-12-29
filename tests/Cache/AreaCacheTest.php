<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cache;

use DomainException;
use InvalidArgumentException;
use Middag\Framework\Cache\AreaCache;
use Middag\Framework\Cache\CacheArea;
use Middag\Framework\Cache\Internal\GuardedPool;
use Middag\Framework\Cache\Internal\OpenTransaction;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Tests\Cache\Support\RemotePool;
use Middag\Framework\Tests\Cache\Support\RemoteStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use RuntimeException;
use stdClass;
use Stringable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * FW-023: an entry of the cache of the application has a period and an owner,
 * and what comes back is checked.
 *
 * @internal
 */
#[CoversClass(AreaCache::class)]
#[CoversClass(CacheArea::class)]
#[CoversClass(GuardedPool::class)]
#[CoversClass(OpenTransaction::class)]
final class AreaCacheTest extends TestCase
{
    private int $readings = 0;

    #[Test]
    public function theSecondReadingComesFromTheCacheUntilThePeriodEnds(): void
    {
        $clock = new MockClock();
        $cache = new AreaCache(new ArrayAdapter(clock: $clock));

        self::assertSame('History', $this->read($cache, 'History'));
        self::assertSame('History', $this->read($cache, 'Art'));
        self::assertSame(1, $this->readings);

        $clock->sleep(301);
        self::assertSame('Art', $this->read($cache, 'Art'));
    }

    #[Test]
    public function whatDoesNotExistIsKeptForLessTime(): void
    {
        $accepts = static fn (mixed $value): bool => $value === null || is_string($value);

        foreach ([[CacheArea::ofCustomer('course', 300, $accepts), 26, 31], [CacheArea::ofCustomer('course', 300, $accepts, absentSeconds: 100), 89, 101]] as [$area, $kept, $gone]) {
            $clock = new MockClock();
            $cache = new AreaCache(new ArrayAdapter(clock: $clock));

            self::assertNull($cache->remember($area, 'c1', static fn (): ?string => null, 'a'));
            $cache->remember($area, 'c2', static fn (): string => 'Art', 'a');
            $clock->sleep($kept);
            self::assertNull($cache->remember($area, 'c1', static fn (): string => 'History', 'a'));

            $clock->sleep($gone - $kept);
            self::assertSame('History', $cache->remember($area, 'c1', static fn (): string => 'History', 'a'));
            self::assertSame('Art', $cache->remember($area, 'c2', static fn (): string => 'again', 'a'));
        }
    }

    #[Test]
    public function thePeriodOfWhatDoesNotExistIsOfAnAreaThatAcceptsNull(): void
    {
        $any = static fn (mixed $value): bool => true;
        self::assertSame(1, CacheArea::shared('data', 5, $any)->absentSeconds);
        self::assertSame(300, CacheArea::shared('data', 300, $any, absentSeconds: 300)->absentSeconds);

        foreach ([[$any, 0], [$any, 301], [is_string(...), 30]] as [$accepts, $seconds]) {
            foreach ([CacheArea::ofCustomer(...), CacheArea::shared(...)] as $declare) {
                try {
                    $declare('data', 300, $accepts, 1, $seconds);
                } catch (InvalidArgumentException $exception) {
                    self::assertStringContainsString('"data"', $exception->getMessage());

                    continue;
                }

                self::fail('A period for what does not exist was accepted where it does not serve.');
            }
        }
    }

    #[Test]
    public function entriesMadeTogetherDoNotEndTogetherAndNeverAfterThePeriod(): void
    {
        $clock = new MockClock();
        $cache = new AreaCache(new ArrayAdapter(clock: $clock));
        $area = CacheArea::shared('data', 1000, is_string(...));
        $gone = function () use ($cache, $area): int {
            $read = 0;

            for ($id = 0; $id < 200; ++$id) {
                $cache->remember($area, $id, static function () use (&$read): string {
                    ++$read;

                    return 'x';
                });
            }

            return $read;
        };

        self::assertSame(200, $gone());
        $clock->sleep(899);
        self::assertSame(0, $gone(), 'At most one tenth earlier.');

        $clock->sleep(50);
        $half = $gone();
        self::assertGreaterThan(0, $half);
        self::assertLessThan(200, $half);

        $clock->sleep(1001);
        self::assertSame(200, $gone());
    }

    #[Test]
    public function oneCustomerNeverReadsTheEntryOfAnother(): void
    {
        $cache = new AreaCache(new ArrayAdapter());

        self::assertSame('Of A', $cache->remember($this->course(), 'c1', static fn (): string => 'Of A', 'a'));
        self::assertSame('Of B', $cache->remember($this->course(), 'c1', static fn (): string => 'Of B', 'b'));
        self::assertSame('Of A', $cache->remember($this->course(), 'c1', static fn (): string => 'again', 'a'));

        // The owner and the id never make the key of another pair.
        self::assertSame('other', $cache->remember($this->course(), ['1', 'c1'], static fn (): string => 'other', 'a'));
        self::assertSame('one more', $cache->remember($this->course(), '1,2:c1', static fn (): string => 'one more', 'a'));
        self::assertSame('of 12', $cache->remember($this->course(), '3', static fn (): string => 'of 12', 12));
        self::assertSame('of 1', $cache->remember($this->course(), '23', static fn (): string => 'of 1', 1));
    }

    #[Test]
    public function theOwnerIsSaidExactlyWhereTheAreaHasOne(): void
    {
        $cache = new AreaCache(new ArrayAdapter());
        $currency = CacheArea::shared('currency', 300, is_string(...));

        self::assertSame('Real', $cache->remember($currency, 'BRL', static fn (): string => 'Real'));
        self::assertSame('Real', $cache->remember($currency, 'BRL', static fn (): string => 'again'));

        foreach ([[$this->course(), null], [$this->course(), ''], [$this->course(), ' '], [$this->course(), 0], [$this->course(), '0'], [$currency, 'a']] as [$area, $owner]) {
            foreach (['remember', 'forget'] as $method) {
                try {
                    $method === 'forget' ? $cache->forget($area, 'c1', $owner) : $cache->remember($area, 'c1', static fn (): string => 'never', $owner);
                } catch (InvalidArgumentException $exception) {
                    self::assertStringContainsString($area->name, $exception->getMessage());

                    continue;
                }

                self::fail('An owner that is missing, or that is too much, was accepted.');
            }
        }
    }

    #[Test]
    public function whatChangesTheAnswerIsInTheId(): void
    {
        $cache = new AreaCache(new ArrayAdapter());

        self::assertSame('História', $cache->remember($this->course(), ['c1', 'pt'], static fn (): string => 'História', 'a'));
        self::assertSame('History', $cache->remember($this->course(), ['c1', 'en'], static fn (): string => 'History', 'a'));
        self::assertSame('História', $cache->remember($this->course(), ['c1', 'pt'], static fn (): string => 'again', 'a'));
    }

    #[Test]
    public function theKeyHasNoDataOfAPerson(): void
    {
        $pool = new ArrayAdapter();
        (new AreaCache($pool))->remember($this->course(), 'maria@example.org', static fn (): string => 'x', 'customer-of-maria');

        $keys = array_keys($pool->getValues());
        self::assertCount(1, $keys);
        self::assertMatchesRegularExpression('/^course\.1\.customer\.[0-9a-f]{64}$/D', (string) $keys[0]);
    }

    #[Test]
    #[DataProvider('spoiled')]
    public function anEntryThatDoesNotServeCountsAsAbsentAndIsReplaced(mixed $entry): void
    {
        $pool = new ArrayAdapter();
        $cache = new AreaCache($pool);
        $this->read($cache, 'History');

        $item = $pool->getItem((string) array_keys($pool->getValues())[0]);
        $pool->save($item->set($entry));

        self::assertSame('Art', $this->read($cache, 'Art'));
        self::assertSame('Art', $this->read($cache, 'again'));
        self::assertSame(2, $this->readings);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function spoiled(): iterable
    {
        yield 'half of a text' => ['{half'];

        yield 'another shape' => ['{"value":[1,2]}'];

        yield 'no value' => ['{"other":"x"}'];

        yield 'null' => ['{"value":null}'];

        yield 'not a text' => [['value' => 'x']];

        yield 'an object' => [new stdClass()];
    }

    #[Test]
    public function twoVersionsOfTheProgramDoNotReadEachOther(): void
    {
        $cache = new AreaCache(new ArrayAdapter());
        $next = CacheArea::ofCustomer('course', 300, is_string(...), format: 2);

        $this->read($cache, 'one');
        self::assertSame('two', $cache->remember($next, 'c1', static fn (): string => 'two', 'a'));
        self::assertSame('one', $this->read($cache, 'again'));
    }

    #[Test]
    public function dataComesBackAsItWas(): void
    {
        $cache = new AreaCache(new ArrayAdapter());
        $area = CacheArea::shared('data', 300, is_array(...));
        $data = ['n' => 1, 'f' => 1.0, 'b' => false, 'none' => null, 'list' => [3, 2], 7 => 'sétima', 'deep' => ['a' => ['b' => []]]];

        self::assertSame($data, $cache->remember($area, 1, static fn (): array => $data));
        self::assertSame($data, $cache->remember($area, 1, static fn (): array => []));
    }

    #[Test]
    public function anObjectIsRefusedAlsoInsideAListAndWithTheCacheOff(): void
    {
        $store = new RemoteStore();
        $area = CacheArea::shared('data', 300, static fn (mixed $value): bool => true);

        foreach ([true, false] as $up) {
            $store->up = $up;

            foreach ([new stdClass(), ['deep' => [new stdClass()]]] as $value) {
                try {
                    (new AreaCache(new RemotePool($store)))->remember($area, 'o', static fn (): mixed => $value);
                    self::fail('An object was accepted.');
                } catch (InvalidArgumentException $exception) {
                    self::assertStringContainsString('stdClass', $exception->getMessage());
                }
            }
        }
    }

    #[Test]
    public function whatIsNotToBeKeptReachesTheCaller(): void
    {
        $log = $this->log();
        $cache = new AreaCache(new ArrayAdapter(), $log);

        foreach ([null, 12, "\xB1\x31"] as $value) {
            foreach ([1, 2] as $time) {
                $this->readings = 0;
                self::assertSame($value, $this->read($cache, $value), (string) $time);
                self::assertSame(1, $this->readings, 'It was kept.');
            }
        }

        // Nothing for the null: a record that does not exist is no error.
        self::assertSame(['warning', 'warning', 'error', 'error'], $log->levels);
    }

    #[Test]
    public function anErrorOfTheSourceReachesTheCallerAndIsNotKept(): void
    {
        $log = $this->log();
        $cache = new AreaCache(new ArrayAdapter(), $log);

        try {
            $cache->remember($this->course(), 'c1', static fn (): string => throw new DomainException('The source is off.'), 'a');
            self::fail('The error was hidden.');
        } catch (DomainException $domainException) {
            self::assertSame('The source is off.', $domainException->getMessage());
        }

        self::assertSame([], $log->levels);
        self::assertSame('History', $this->read($cache, 'History'));
    }

    #[Test]
    public function aCacheThatFailsNeverStopsTheWork(): void
    {
        $broken = $this->createStub(CacheInterface::class);
        $broken->method('get')->willThrowException(new RuntimeException('No such area.'));
        $broken->method('delete')->willThrowException(new RuntimeException('No such area.'));
        $log = $this->log();
        $cache = new AreaCache($broken, $log);

        self::assertSame('History', $this->read($cache, 'History'));
        self::assertSame(1, $this->readings);
        $cache->forget($this->course(), 'c1', 'a');
        self::assertSame(['error', 'error'], $log->levels);

        $store = new RemoteStore();
        $store->up = false;
        self::assertSame('Art', $this->read(new AreaCache(new RemotePool($store)), 'Art'));
    }

    #[Test]
    public function theSourceIsReadOnceWhenTheCacheFailsAfterIt(): void
    {
        $late = $this->createStub(CacheInterface::class);
        $late->method('get')->willReturnCallback(static function (string $key, callable $callback): never {
            $save = true;
            $callback((new ArrayAdapter())->getItem($key), $save);

            throw new RuntimeException('It failed when it wrote.');
        });

        self::assertSame('History', $this->read(new AreaCache($late), 'History'));
        self::assertSame(1, $this->readings);
    }

    #[Test]
    public function anEntryIsClearedAfterTheCommit(): void
    {
        $transaction = new AfterCommitQueue(new NullLogger());
        $cache = new AreaCache(GuardedPool::over(new ArrayAdapter(), transaction: new OpenTransaction(static fn (): AfterCommitQueue => $transaction)));
        $this->read($cache, 'old');

        $transaction->open();
        $cache->forget($this->course(), 'c1', 'a');
        self::assertSame('inside', $this->read($cache, 'inside'));
        $transaction->rollback();
        self::assertSame('old', $this->read($cache, 'again'));

        $transaction->open();
        $cache->forget($this->course(), 'c1', 'a');
        $transaction->commit();
        self::assertSame('new', $this->read($cache, 'new'));
    }

    #[Test]
    #[DataProvider('wrongAreas')]
    public function anAreaWithNoPeriodOrNoNameDoesNotExist(string $name, int $seconds, int $format): void
    {
        $this->expectException(InvalidArgumentException::class);

        CacheArea::shared($name, $seconds, is_string(...), $format);
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function wrongAreas(): iterable
    {
        yield 'no period' => ['x', 0, 1];

        yield 'a period that ended' => ['x', -1, 1];

        yield 'no name' => ['', 60, 1];

        yield 'a name with another area inside' => ['x.1', 60, 1];

        yield 'no format' => ['x', 60, 0];
    }

    #[Test]
    public function theContainerGivesIt(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        FrameworkDefaults::register($container);
        $container->getDefinition(AreaCache::class)->setPublic(true);
        $container->compile();

        $cache = $container->get(AreaCache::class);
        self::assertInstanceOf(AreaCache::class, $cache);
        self::assertSame('History', $this->read($cache, 'History'));
        self::assertSame('History', $this->read($cache, 'again'));
    }

    private function course(): CacheArea
    {
        return CacheArea::ofCustomer('course', 300, is_string(...));
    }

    private function read(AreaCache $cache, mixed $source): mixed
    {
        return $cache->remember($this->course(), 'c1', function () use ($source): mixed {
            ++$this->readings;

            return $source;
        }, 'a');
    }

    /**
     * @return AbstractLogger&object{levels: list<string>}
     */
    private function log(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->levels[] = (string) $level;
            }
        };
    }
}
