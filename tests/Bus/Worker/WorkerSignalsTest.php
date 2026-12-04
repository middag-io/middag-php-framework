<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Worker;

use LogicException;
use Middag\Framework\Bus\Worker\WorkerFactory;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Middag\Framework\Tests\Bus\Worker\Support\WorkerContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Messenger\Worker;

/**
 * `WorkerRunOptions::$signals`: a signal stops the run, the previous handlers
 * come back after it, also when it throws, an empty list installs none, and a
 * non-empty list without pcntl is refused (FW-008, The worker).
 *
 * @internal
 */
#[CoversClass(WorkerFactory::class)]
#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class WorkerSignalsTest extends TestCase
{
    /** @var callable|int */
    private mixed $previousHandler;

    private bool $previousAsync;

    protected function setUp(): void
    {
        $this->previousHandler = pcntl_signal_get_handler(SIGUSR1);
        $this->previousAsync = pcntl_async_signals();
    }

    protected function tearDown(): void
    {
        pcntl_signal(SIGUSR1, $this->previousHandler);
        pcntl_async_signals($this->previousAsync);
    }

    #[Test]
    public function aSignalStopsTheRun(): void
    {
        $container = WorkerContainer::build();
        $gets = 0;
        $receiver = WorkerContainer::callbackReceiver(static function (int $round) use (&$gets): void {
            $gets = $round;

            if ($round === 2) {
                posix_kill(posix_getpid(), SIGUSR1);
            }
        });

        // No limit and no idle stop: only the signal can end this run.
        WorkerContainer::factory($container)->run(
            ['async' => $receiver],
            new WorkerRunOptions(sleepMicroseconds: 0, signals: [SIGUSR1]),
        );

        self::assertSame(2, $gets);
    }

    #[Test]
    public function thePreviousHandlerAndAsyncModeAreRestoredAfterTheRun(): void
    {
        $handler = static function (): void {};
        pcntl_signal(SIGUSR1, $handler);
        pcntl_async_signals(false);
        $container = WorkerContainer::build();

        WorkerContainer::factory($container)->run(
            ['async' => WorkerContainer::async($container)],
            new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0, signals: [SIGUSR1]),
        );

        self::assertSame($handler, pcntl_signal_get_handler(SIGUSR1));
        self::assertFalse(pcntl_async_signals());
    }

    #[Test]
    public function thePreviousHandlerIsRestoredWhenTheRunThrows(): void
    {
        $handler = static function (): void {};
        pcntl_signal(SIGUSR1, $handler);
        pcntl_async_signals(false);
        $container = WorkerContainer::build();
        $receiver = WorkerContainer::callbackReceiver(static function (): never {
            throw new RuntimeException('receiver down');
        });

        try {
            WorkerContainer::factory($container)->run(
                ['async' => $receiver],
                new WorkerRunOptions(sleepMicroseconds: 0, signals: [SIGUSR1]),
            );
            self::fail('The receiver exception must propagate.');
        } catch (RuntimeException) {
            // expected
        }

        self::assertSame($handler, pcntl_signal_get_handler(SIGUSR1));
        self::assertFalse(pcntl_async_signals());
    }

    #[Test]
    public function anEmptyListInstallsNoHandler(): void
    {
        pcntl_signal(SIGUSR1, SIG_DFL);
        pcntl_async_signals(false);
        $container = WorkerContainer::build();
        $during = null;
        $async = null;
        $receiver = WorkerContainer::callbackReceiver(static function () use (&$during, &$async): void {
            $during = pcntl_signal_get_handler(SIGUSR1);
            $async = pcntl_async_signals();
        });

        WorkerContainer::factory($container)->run(
            ['async' => $receiver],
            new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0),
        );

        self::assertSame(SIG_DFL, $during);
        self::assertFalse($async);
    }

    #[Test]
    public function aNonEmptyListWithoutPcntlThrows(): void
    {
        $container = WorkerContainer::build();
        $factory = new WorkerFactory(
            $container->get('event_dispatcher'),
            $container->get('messenger.bus.default'),
            pcntl: false,
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('pcntl');

        $factory->run(
            ['async' => WorkerContainer::async($container)],
            new WorkerRunOptions(stopWhenIdle: true, signals: [SIGTERM]),
        );
    }

    #[Test]
    public function theSignalHandlerStopsTheWorkerOfThatRunOnly(): void
    {
        $container = WorkerContainer::build();
        $factory = WorkerContainer::factory($container);
        $other = $factory->create(['async' => WorkerContainer::async($container)], new WorkerRunOptions());
        $receiver = WorkerContainer::callbackReceiver(static function (): void {
            posix_kill(posix_getpid(), SIGUSR1);
        });

        $factory->run(['async' => $receiver], new WorkerRunOptions(sleepMicroseconds: 0, signals: [SIGUSR1]));

        self::assertFalse((new ReflectionProperty(Worker::class, 'shouldStop'))->getValue($other));
    }
}
