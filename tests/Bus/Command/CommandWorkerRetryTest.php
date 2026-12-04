<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Command;

use Closure;
use LogicException;
use Middag\Framework\Bus\Command\CommandWorker;
use Middag\Framework\Bus\Contract\MessageBusInterface;
use Middag\Framework\Bus\Contract\TransportInterface;
use Middag\Framework\Bus\Retry\AttemptableInterface;
use Middag\Framework\Bus\Retry\AttemptStamp;
use Middag\Framework\Bus\Retry\FailureClassifier;
use Middag\Framework\Bus\Retry\MultiplierRetryPolicy;
use Middag\Framework\Bus\Retry\RedeliveryAttempt;
use Middag\Framework\Bus\Retry\RetryPolicyInterface;
use Middag\Framework\Bus\Transport\InMemoryTransport;
use Middag\Framework\Tests\Bus\Command\Fixture\FixedRetryPolicy;
use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Retry\Fixture\FakeAttemptable;
use Middag\Framework\Tests\Bus\Retry\Fixture\InMemoryAttemptStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Throwable;

/**
 * Handler failures follow symfony/messenger's retry rules: the envelope is
 * re-sent with a delay when there is no row behind it, recoverable and
 * unrecoverable exceptions override the policy, and a HandlerFailedException
 * is read through the exceptions it wraps.
 *
 * @internal
 */
#[CoversClass(CommandWorker::class)]
#[CoversClass(FailureClassifier::class)]
#[CoversClass(RedeliveryAttempt::class)]
final class CommandWorkerRetryTest extends TestCase
{
    #[Test]
    public function withoutARowTheMessageIsRetriedThreeTimesWithSymfonyBackoffThenRejected(): void
    {
        $clock = new MockClock();
        $transport = new InMemoryTransport(clock: $clock);
        $transport->send(new Envelope(new RecordCommand('flaky')));

        $logger = new RecordingLogger();
        $calls = 0;

        $worker = new CommandWorker(
            $transport,
            $this->bus(static function () use (&$calls): never {
                ++$calls;

                throw new RuntimeException('down');
            }),
            retryPolicy: new MultiplierRetryPolicy(jitter: false),
            logger: $logger,
        );

        $delays = [];
        for ($retry = 1; $retry <= 3; ++$retry) {
            self::assertSame(1, $worker->drain());
            self::assertSame([], iterator_to_array($transport->get()), 'the retry copy is not due before its delay');
            $clock->sleep(60);
            $queued = iterator_to_array($transport->get());
            self::assertCount(1, $queued);
            self::assertSame($retry, $queued[0]->last(RedeliveryStamp::class)?->getRetryCount());
            $delays[] = $queued[0]->last(DelayStamp::class)?->getDelay();
        }

        self::assertSame([1000, 2000, 4000], $delays, 'Symfony default backoff: 1000 ms, x2');

        self::assertSame(1, $worker->drain());
        self::assertSame(4, $calls, 'the first attempt plus 3 retries');
        self::assertSame([], iterator_to_array($transport->get()), 'rejected once the retries are spent');
        self::assertCount(1, $logger->messagesAtLevel('error'));
    }

    #[Test]
    public function withoutAPolicyTheDefaultMultiplierPolicyDecides(): void
    {
        $clock = new MockClock();
        $transport = new InMemoryTransport(clock: $clock);
        $transport->send(new Envelope(new RecordCommand('flaky')));

        $worker = new CommandWorker($transport, $this->throwingBus(new RuntimeException('down')));
        $worker->drain();

        $clock->sleep(60);

        $queued = iterator_to_array($transport->get());
        self::assertCount(1, $queued);
        $delay = $queued[0]->last(DelayStamp::class)?->getDelay();
        self::assertNotNull($delay);
        self::assertGreaterThanOrEqual(0, $delay);
        self::assertLessThanOrEqual(1000, $delay, 'full jitter over the 1000 ms base delay');
    }

    #[Test]
    public function anUnrecoverableExceptionIsNeverRetried(): void
    {
        $transport = new InMemoryTransport();
        $transport->send(new Envelope(new RecordCommand('poison')));

        $worker = new CommandWorker(
            $transport,
            $this->throwingBus(new UnrecoverableMessageHandlingException('never again')),
            retryPolicy: new FixedRetryPolicy(retryable: true),
        );

        self::assertSame(1, $worker->drain());
        self::assertSame([], iterator_to_array($transport->get()));
    }

    #[Test]
    public function aRecoverableExceptionRetriesPastTheLimitWithItsOwnDelay(): void
    {
        $clock = new MockClock();
        $transport = new InMemoryTransport(clock: $clock);
        $transport->send(new Envelope(new RecordCommand('later'), [new RedeliveryStamp(3)]));

        $worker = new CommandWorker(
            $transport,
            $this->throwingBus(new RecoverableMessageHandlingException('try later', retryDelay: 30_000)),
            retryPolicy: new FixedRetryPolicy(retryable: false),
        );

        $worker->drain();

        $clock->sleep(60);

        $queued = iterator_to_array($transport->get());
        self::assertCount(1, $queued);
        self::assertSame(4, $queued[0]->last(RedeliveryStamp::class)?->getRetryCount());
        self::assertSame(30_000, $queued[0]->last(DelayStamp::class)?->getDelay());
    }

    #[Test]
    public function aHandlerFailedExceptionIsReadThroughTheExceptionsItWraps(): void
    {
        $envelope = new Envelope(new RecordCommand('x'));

        $allUnrecoverable = new HandlerFailedException($envelope, [new UnrecoverableMessageHandlingException('a')]);
        self::assertFalse(FailureClassifier::forcedRetry($allUnrecoverable));

        // Read in order, like Symfony: the scan stops at the first wrapped
        // exception that is neither recoverable nor unrecoverable.
        $oneRecoverable = new HandlerFailedException($envelope, [
            new RecoverableMessageHandlingException('c', retryDelay: 500),
            new RecoverableMessageHandlingException('d', retryDelay: 200),
            new RuntimeException('b'),
        ]);
        self::assertTrue(FailureClassifier::forcedRetry($oneRecoverable));
        self::assertSame(200, FailureClassifier::retryDelay($oneRecoverable), 'the shortest delay wins');

        $plain = new HandlerFailedException($envelope, [new RuntimeException('e'), new UnrecoverableMessageHandlingException('f')]);
        self::assertNull(FailureClassifier::forcedRetry($plain), 'mixed: the policy decides');
        self::assertNull(FailureClassifier::retryDelay($plain));
        self::assertSame('e', FailureClassifier::cause($plain)->getMessage());
    }

    #[Test]
    public function thePolicyAndTheStoreReceiveTheHandlersOwnException(): void
    {
        $transport = new InMemoryTransport();
        $handlerException = new RuntimeException('the real cause');
        $transport->send((new Envelope(new RecordCommand('row')))->with(new AttemptStamp(5, new FakeAttemptable(attempts: 1, maxAttempts: 3))));
        $store = new InMemoryAttemptStore();
        $policy = $this->recordingPolicy();

        $worker = new CommandWorker(
            $transport,
            $this->throwingBus(new HandlerFailedException(new Envelope(new RecordCommand('row')), [$handlerException])),
            retryPolicy: $policy,
            attemptStore: $store,
        );

        $worker->drain();

        self::assertSame([$handlerException], $policy->seen);
        self::assertSame($handlerException, $store->failures[5]['exception'] ?? null);
    }

    #[Test]
    public function anUnrecoverableExceptionMarksTheRowDeadEvenWhenThePolicyWouldRetry(): void
    {
        $transport = new InMemoryTransport();
        $transport->send((new Envelope(new RecordCommand('row')))->with(new AttemptStamp(6, new FakeAttemptable(attempts: 1, maxAttempts: 3))));

        $store = new InMemoryAttemptStore();

        $worker = new CommandWorker(
            $transport,
            $this->throwingBus(new UnrecoverableMessageHandlingException('bad input')),
            retryPolicy: new FixedRetryPolicy(retryable: true),
            attemptStore: $store,
        );

        $worker->drain();

        self::assertSame([6], $store->dead);
        self::assertSame([], $store->failures);
    }

    #[Test]
    public function aRecoverableExceptionRecordsARetryOnTheRowEvenWhenThePolicySaysNo(): void
    {
        $transport = new InMemoryTransport();
        $transport->send((new Envelope(new RecordCommand('row')))->with(new AttemptStamp(8, new FakeAttemptable(attempts: 3, maxAttempts: 3))));

        $store = new InMemoryAttemptStore();

        $before = time();
        $worker = new CommandWorker(
            $transport,
            $this->throwingBus(new RecoverableMessageHandlingException('busy', retryDelay: 60_000)),
            retryPolicy: new FixedRetryPolicy(retryable: false),
            attemptStore: $store,
        );
        $worker->drain();

        self::assertSame([], $store->dead);
        self::assertGreaterThanOrEqual($before + 60, $store->failures[8]['availableAt'] ?? 0);
    }

    #[Test]
    public function whenTheRetryCannotBeSentTheOriginalIsNotRejected(): void
    {
        $transport = new class implements TransportInterface {
            /** @var list<Envelope> */
            public array $rejected = [];

            public function __construct(private ?Envelope $queued = new Envelope(new RecordCommand('stuck'))) {}

            public function get(): iterable
            {
                $queued = $this->queued;
                $this->queued = null;

                return $queued instanceof Envelope ? [$queued] : [];
            }

            public function ack(Envelope $envelope): void {}

            public function reject(Envelope $envelope): void
            {
                $this->rejected[] = $envelope;
            }

            public function send(Envelope $envelope): Envelope
            {
                throw new RuntimeException('broker down');
            }
        };
        $logger = new RecordingLogger();

        $worker = new CommandWorker($transport, $this->throwingBus(new RuntimeException('down')), logger: $logger);

        self::assertSame(1, $worker->drain());
        self::assertSame([], $transport->rejected, 'left on the transport for its own redelivery');
        self::assertCount(1, $logger->messagesAtLevel('error'));
    }

    #[Test]
    public function stampHistoryIsLimitedOnAMessageRetriedManyTimes(): void
    {
        $stamps = [];
        for ($i = 1; $i <= 12; ++$i) {
            $stamps[] = new RedeliveryStamp($i);
        }

        $transport = new InMemoryTransport();
        $transport->send(new Envelope(new RecordCommand('again'), $stamps));

        $worker = new CommandWorker($transport, $this->throwingBus(new RecoverableMessageHandlingException('again', retryDelay: 0)));
        $worker->drain();

        $queued = iterator_to_array($transport->get());
        self::assertCount(1, $queued);
        $history = $queued[0]->all(RedeliveryStamp::class);
        self::assertCount(10, $history);
        self::assertSame(1, $history[0]->getRetryCount(), 'the first stamp is kept');
        self::assertSame(13, $history[9]->getRetryCount(), 'the new stamp is last');
    }

    /**
     * @return object{seen: list<Throwable>}&RetryPolicyInterface
     */
    private function recordingPolicy(): RetryPolicyInterface
    {
        return new class implements RetryPolicyInterface {
            /** @var list<Throwable> */
            public array $seen = [];

            public function isRetryable(AttemptableInterface $item, ?Throwable $e = null): bool
            {
                if (!$e instanceof Throwable) {
                    throw new LogicException('The worker always passes the exception.');
                }

                $this->seen[] = $e;

                return true;
            }

            public function getWaitingTime(AttemptableInterface $item, ?Throwable $e = null): int
            {
                return 0;
            }
        };
    }

    private function throwingBus(Throwable $exception): MessageBusInterface
    {
        return $this->bus(static function () use ($exception): never {
            throw $exception;
        });
    }

    private function bus(Closure $onDispatch): MessageBusInterface
    {
        return new readonly class($onDispatch) implements MessageBusInterface {
            public function __construct(private Closure $onDispatch) {}

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = $message instanceof Envelope ? $message : new Envelope($message);

                ($this->onDispatch)($envelope->getMessage());

                return $envelope;
            }
        };
    }
}
