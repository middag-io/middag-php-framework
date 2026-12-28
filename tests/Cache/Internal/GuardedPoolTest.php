<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cache\Internal;

use InvalidArgumentException;
use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Cache\Internal\FailureListener;
use Middag\Framework\Cache\Internal\FailurePause;
use Middag\Framework\Cache\Internal\GuardedPool;
use Middag\Framework\Cache\Internal\TagAwareGuardedPool;
use Middag\Framework\Tests\Cache\Support\RemotePool;
use Middag\Framework\Tests\Cache\Support\RemoteStore;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Cache\InvalidArgumentException as InvalidKey;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\SimpleCache\CacheInterface as Psr16;
use RuntimeException;
use Stringable;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Contracts\Cache\CacheInterface as CacheContract;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * What a reading and a clearing do when the pool is off or full.
 *
 * @internal
 */
#[CoversClass(GuardedPool::class)]
#[CoversClass(TagAwareGuardedPool::class)]
#[CoversClass(FailurePause::class)]
#[CoversClass(FailureListener::class)]
#[CoversClass(CacheBindings::class)]
final class GuardedPoolTest extends TestCase
{
    private MockClock $clock;

    private RemoteStore $store;

    private RemotePool $bound;

    private GuardedPool $pool;

    /** What the source says now. */
    private string $source = 'History';

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-01-01 00:00:00');
        $this->store = new RemoteStore($this->clock);
        $this->bound = new RemotePool($this->store);
        $this->pool = GuardedPool::over($this->bound, new FailurePause(30, $this->clock));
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
    public function thePauseIsThirtySecondsAndTheApplicationMayChangeIt(): void
    {
        foreach ([null => 30, 5 => 5] as $given => $seconds) {
            $this->store->up = true;
            $pool = $this->container($given === '' ? null : (int) $given)->get(Psr16::class);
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
    public function aNegativePauseIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FailurePause(-1);
    }

    private function container(?int $seconds): ContainerBuilder
    {
        $container = new ContainerBuilder();

        if ($seconds !== null) {
            $container->setParameter(CacheBindings::FAILURE_PAUSE_PARAMETER, $seconds);
        }

        $container->register(CacheBindings::SERVICE_ID, RemotePool::class)->setSynthetic(true);
        $container->register(ClockInterface::class, MockClock::class)->setSynthetic(true);
        CacheBindings::register($container);
        PublishForTestPass::publish($container, AdapterInterface::class, CacheContract::class, Psr16::class);
        $container->compile();
        $container->set(CacheBindings::SERVICE_ID, new RemotePool($this->store));
        $container->set(ClockInterface::class, $this->clock);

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
}
