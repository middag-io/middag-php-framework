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

use InvalidArgumentException;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Middag\Framework\Tests\Bus\Worker\Fixture\WorkerJob;
use Middag\Framework\Tests\Bus\Worker\Fixture\WorkerJobHandler;
use Middag\Framework\Tests\Bus\Worker\Support\WorkerContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The bounds of one worker run: each limit is a positive integer or null, the
 * idle sleep is not negative, signals are signal numbers, and the failure limit
 * stops the run after that many failed messages (FW-008, The worker).
 *
 * @internal
 */
#[CoversClass(WorkerRunOptions::class)]
final class WorkerRunOptionsTest extends TestCase
{
    /**
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('invalidOptions')]
    public function anInvalidOptionIsRefusedNamingIt(array $arguments, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new WorkerRunOptions(...$arguments);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidOptions(): iterable
    {
        yield 'message limit 0' => [['messageLimit' => 0], '$messageLimit must be a positive integer or null, 0 given'];

        yield 'memory limit below 1' => [['memoryLimit' => -1], '$memoryLimit must be a positive integer or null, -1 given'];

        yield 'time limit 0' => [['timeLimit' => 0], '$timeLimit must be a positive integer or null'];

        yield 'failure limit 0' => [['failureLimit' => 0], '$failureLimit must be a positive integer or null'];

        yield 'negative sleep' => [['sleepMicroseconds' => -1], '$sleepMicroseconds must not be negative'];

        yield 'signal 0' => [['signals' => [15, 0]], '$signals must be a list of signal numbers'];
    }

    #[Test]
    public function theBoundaryValuesAreAccepted(): void
    {
        $options = new WorkerRunOptions(messageLimit: 1, memoryLimit: 1, timeLimit: 1, failureLimit: 1, sleepMicroseconds: 0, signals: [1]);

        self::assertSame(['sleep' => 0, 'time_limit' => 1], $options->toRunOptions());
    }

    #[Test]
    public function theFailureLimitStopsTheRunAfterThatManyFailedMessages(): void
    {
        $queue = static function (): array {
            $container = WorkerContainer::build(maxRetries: 0);
            $bus = $container->get('messenger.bus.default');

            foreach (['unrecoverable', 'unrecoverable', 'a'] as $value) {
                $bus->dispatch(new WorkerJob($value));
            }

            return [$container, WorkerContainer::async($container)];
        };

        [$container, $async] = $queue();
        WorkerContainer::factory($container)->run(['async' => $async], new WorkerRunOptions(stopWhenIdle: true, sleepMicroseconds: 0));
        self::assertSame(['unrecoverable', 'unrecoverable', 'a'], WorkerJobHandler::$attempts, 'without a failure limit the run drains the queue');

        [$container, $async] = $queue();
        WorkerContainer::factory($container)->run(['async' => $async], new WorkerRunOptions(failureLimit: 2, stopWhenIdle: true, sleepMicroseconds: 0));

        self::assertSame(['unrecoverable', 'unrecoverable'], WorkerJobHandler::$attempts, 'the run stops after the second failed message');
        self::assertCount(2, WorkerContainer::failed($container)->getSent());
        self::assertCount(1, iterator_to_array($async->get()), 'the third message is still queued');
    }
}
