<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Logging;

use InvalidArgumentException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Logging\DebugSwitch;
use Middag\Framework\Logging\Handler\DebugSwitchHandler;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The detailed log of one part, for up to one hour.
 *
 * @internal
 */
#[CoversClass(DebugSwitch::class)]
#[CoversClass(DebugSwitchHandler::class)]
#[CoversClass(LoggerFactory::class)]
final class DebugSwitchTest extends TestCase
{
    private string $dir;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/middag_debug_' . bin2hex(random_bytes(6));
        $this->clock = new MockClock();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    #[Test]
    public function itIsOnForOnePartAndTurnsItselfOff(): void
    {
        $switch = new DebugSwitch(new ArrayAdapter(clock: $this->clock), $this->clock);
        self::assertFalse($switch->isOn('orders'));

        self::assertSame($this->clock->now()->getTimestamp() + 1800, $switch->turnOn('orders', 1800)->getTimestamp());
        self::assertTrue($switch->isOn('orders'));
        self::assertFalse($switch->isOn('files'));

        $this->clock->sleep(1799);
        self::assertTrue($switch->isOn('orders'));

        $this->clock->sleep(1);
        self::assertFalse($switch->isOn('orders'));
    }

    #[Test]
    #[DataProvider('times')]
    public function moreThanOneHourAndNoTimeAreRefused(int $seconds): void
    {
        $switch = new DebugSwitch(new ArrayAdapter(), $this->clock);

        try {
            $switch->turnOn('orders', $seconds);
            self::fail('The time was accepted.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertStringContainsString('from 1 to 3600 seconds', $invalidArgumentException->getMessage());
        }

        self::assertFalse($switch->isOn('orders'));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function times(): iterable
    {
        yield 'a second more than an hour' => [3601];

        yield 'a day' => [86_400];

        yield 'nothing' => [0];

        yield 'before now' => [-1];
    }

    #[Test]
    public function anotherProcessSeesItOnAndOffWithoutStartingAgain(): void
    {
        $web = $this->process();
        $worker = $this->process();
        self::assertFalse($worker->isOn('orders'));

        $web->turnOn('orders', 3600);
        $this->clock->sleep(5);
        self::assertTrue($worker->isOn('orders'));

        $web->turnOff('orders');
        self::assertFalse($web->isOn('orders'));
        $this->clock->sleep(5);
        self::assertFalse($worker->isOn('orders'));
    }

    #[Test]
    public function aChannelWritesItsDetailsOnlyWhileItsPartIsOn(): void
    {
        $switch = $this->process();
        $factory = new LoggerFactory($this->dir . '/logs', new NullActorResolver(), new NullOriginResolver(), debug: $switch);

        $factory->forChannel('orders')->info('order_created');
        $factory->forChannel('orders')->debug('before');
        $switch->turnOn('orders', 60);
        $factory->forChannel('orders')->debug('during', ['password' => 'hunter2']);
        $factory->forChannel('files')->debug('another part');
        $this->clock->sleep(60);
        $factory->forChannel('orders')->debug('after');

        $lines = implode('', array_map(file_get_contents(...), glob($this->dir . '/logs/*/*/*.log') ?: []));
        self::assertMatchesRegularExpression('/INFO: order_created\n.*DEBUG: during\{"password":"\[REDACTED\]"\}\n$/', $lines, $lines);
        self::assertSame(2, substr_count($lines, "\n"));
    }

    #[Test]
    public function theNormalLevelIsWrittenWhenThePoolFails(): void
    {
        $pool = $this->createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willThrowException(new RuntimeException('no disk'));

        $handler = new TestHandler();
        $logger = new Logger('app', [new DebugSwitchHandler($handler, new DebugSwitch($pool, $this->clock), 'app')]);

        $logger->debug('detail');
        $logger->warning('kept');

        self::assertCount(1, $handler->getRecords());
        self::assertTrue($handler->hasWarning('kept'));
    }

    #[Test]
    public function aPoolThatWritesToTheSameLogDoesNotLoop(): void
    {
        $handler = new TestHandler();
        $logger = null;
        $switch = new DebugSwitch(static function () use (&$logger): ArrayAdapter {
            self::assertInstanceOf(Logger::class, $logger);
            $logger->debug('reading the cache');

            return new ArrayAdapter();
        }, $this->clock);
        $logger = new Logger('app', [new DebugSwitchHandler($handler, $switch, 'app')]);

        $logger->debug('detail');

        self::assertCount(0, $handler->getRecords());
    }

    #[Test]
    public function aPoolThatDoesNotKeepItIsAnErrorForWhoTurnsItOn(): void
    {
        $inner = new ArrayAdapter();
        $pool = $this->createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturnCallback($inner->getItem(...));
        $pool->method('save')->willReturn(false);

        $switch = new DebugSwitch($pool, $this->clock);

        try {
            $switch->turnOn('orders', 60);
            self::fail('Nothing was kept, and nobody was told.');
        } catch (MiddagInfrastructureException $middagInfrastructureException) {
            self::assertStringContainsString('"orders" was not turned on', $middagInfrastructureException->getMessage());
        }

        self::assertFalse($switch->isOn('orders'));
    }

    #[Test]
    public function inDebugModeEveryPartIsOn(): void
    {
        self::assertTrue((new DebugSwitch(new ArrayAdapter(), $this->clock, always: true))->isOn('orders'));
    }

    /** A switch with a memory of its own over the pool on the disk, as another process has. */
    private function process(): DebugSwitch
    {
        return new DebugSwitch(new FilesystemAdapter('app', 0, $this->dir . '/cache'), $this->clock);
    }
}
