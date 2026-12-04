<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Conformance;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Throwable;

/**
 * The host task conformance kit (FW-008, Host contract, part 3): every host
 * adapter whose task carries one envelope (a Moodle adhoc task, an Action
 * Scheduler action) extends this class in its own test suite.
 *
 * The task runs a Worker over a receiver that yields the envelope once, and it
 * never rethrows, except in two cases:
 *
 * - the retry or failure send fails: the original is neither acked nor
 *   rejected, the exception propagates and the host redelivers the task;
 * - the host cannot boot the product before the Worker runs: the task
 *   rethrows and writes one `critical` line through the fallback logger.
 *
 * Everywhere else the task completes: an unrecoverable exception goes to the
 * failure transport, a recoverable one (or one the strategy accepts) is sent
 * to the host queue again with `DelayStamp` and `RedeliveryStamp`, and one the
 * strategy refuses goes to the failure transport.
 *
 * The product the host boots registers {@see ConformanceCommandHandler} on its
 * bus. The hooks are the five factories of FW-008 plus three that the plumbing
 * and boot cases need to see and to break what only the host owns:
 * {@see self::failQueueWrites()}, {@see self::originalWasSettled()} and
 * {@see self::criticalLog()}.
 *
 * @api
 */
abstract class HostTaskFailureSemanticsConformanceTestCase extends TestCase
{
    protected function setUp(): void
    {
        ConformanceCommandHandler::reset();
    }

    #[Test]
    final public function anUnrecoverableFailureGoesToTheFailureTransportAndTheTaskCompletes(): void
    {
        $this->runTask(new Envelope(new ConformanceCommand('doomed', ConformanceCommand::UNRECOVERABLE)));

        $this->assertSame(['doomed'], ConformanceCommandHandler::$handled);
        $this->assertSame([], $this->hostQueue(), 'an unrecoverable message is not retried');
        $this->assertTrue($this->originalWasSettled(), 'the task acked or rejected the original');

        $failed = $this->failureTransport()->getSent();

        $this->assertCount(1, $failed);
        $this->assertInstanceOf(ErrorDetailsStamp::class, $failed[0]->last(ErrorDetailsStamp::class));
    }

    #[Test]
    final public function aRecoverableFailureIsSentAgainWithDelayAndRedeliveryStampsAndTheTaskCompletes(): void
    {
        $this->runTask(new Envelope(new ConformanceCommand('later', ConformanceCommand::RECOVERABLE)));

        $this->assertSame(['later'], ConformanceCommandHandler::$handled);
        $this->assertSame([], $this->failureTransport()->getSent(), 'a recoverable failure is retried, not failed');
        $this->assertTrue($this->originalWasSettled(), 'the Worker acked the original');

        $queued = $this->hostQueue();

        $this->assertCount(1, $queued, 'the retry is a new task on the host queue');

        $redelivery = $queued[0]->last(RedeliveryStamp::class);
        $delay = $queued[0]->last(DelayStamp::class);

        $this->assertInstanceOf(RedeliveryStamp::class, $redelivery);
        $this->assertSame(1, $redelivery->getRetryCount());
        $this->assertInstanceOf(DelayStamp::class, $delay);
        $this->assertGreaterThanOrEqual(0, $delay->getDelay());
    }

    #[Test]
    final public function aFailureTheStrategyAcceptsIsSentAgainAndTheTaskCompletes(): void
    {
        $this->runTask(new Envelope(new ConformanceCommand('flaky', ConformanceCommand::FAIL)));

        $this->assertSame([], $this->failureTransport()->getSent());

        $queued = $this->hostQueue();

        $this->assertCount(1, $queued);
        $this->assertSame(1, $queued[0]->last(RedeliveryStamp::class)?->getRetryCount());
    }

    #[Test]
    final public function aFailureAfterTheRetriesAreSpentGoesToTheFailureTransportAndTheTaskCompletes(): void
    {
        $message = new ConformanceCommand('spent', ConformanceCommand::FAIL);

        $this->runTask(new Envelope($message, [new RedeliveryStamp($this->attemptsTheStrategyRefuses($message))]));

        $this->assertSame(['spent'], ConformanceCommandHandler::$handled);
        $this->assertSame([], $this->hostQueue(), 'the strategy refused another retry');
        $this->assertTrue($this->originalWasSettled());
        $this->assertCount(1, $this->failureTransport()->getSent());
    }

    #[Test]
    final public function aFailingRetrySendRethrowsAndLeavesTheOriginalUnacknowledged(): void
    {
        $this->failQueueWrites();

        $thrown = $this->runTaskCatching(new Envelope(new ConformanceCommand('lost', ConformanceCommand::RECOVERABLE)));

        $this->assertInstanceOf(Throwable::class, $thrown, 'the task swallowed a failed retry send: the message would be lost');
        $this->assertFalse($this->originalWasSettled(), 'the original was acked or rejected although the retry was not written');
        $this->assertSame([], $this->hostQueue());
    }

    #[Test]
    final public function aFailingFailureSendRethrowsAndLeavesTheOriginalUnacknowledged(): void
    {
        $this->failQueueWrites();

        $thrown = $this->runTaskCatching(new Envelope(new ConformanceCommand('lost', ConformanceCommand::UNRECOVERABLE)));

        $this->assertInstanceOf(Throwable::class, $thrown, 'the task swallowed a failed failure send: the message would be lost');
        $this->assertFalse($this->originalWasSettled(), 'the original was acked or rejected although it was not written to the failure transport');
        $this->assertSame([], $this->failureTransport()->getSent());
    }

    #[Test]
    final public function aBootFailureRethrowsAndLogsCritical(): void
    {
        $envelope = new Envelope(new ConformanceCommand('never', ConformanceCommand::OK));

        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            try {
                $this->runTaskWithFailingBoot($envelope);
            } catch (AssertionFailedError $e) {
                throw $e;
            } catch (Throwable) {
                continue;
            }

            $this->fail('A task whose product cannot boot must rethrow.');
        }

        $this->assertSame([], ConformanceCommandHandler::$handled, 'nothing was decoded or handled');
        $this->assertSame([], $this->hostQueue());
        $this->assertSame([], $this->failureTransport()->getSent(), 'a boot failure never touches the failure transport');

        $critical = $this->criticalLog();

        $this->assertCount(1, $critical, 'the failed boot is remembered: one critical line however many tasks meet it');
        $this->assertStringContainsString(RuntimeException::class, $critical[0], 'the line names the exception class');
    }

    /**
     * The host task over one envelope, on a product that boots.
     */
    abstract protected function runTask(Envelope $envelope): void;

    /**
     * The same task over a product whose boot throws a
     * {@see RuntimeException}.
     */
    abstract protected function runTaskWithFailingBoot(Envelope $envelope): void;

    /**
     * The envelopes the host queue holds after the task: what the retry
     * listener sent. The envelope of the task itself is not among them.
     *
     * @return list<Envelope>
     */
    abstract protected function hostQueue(): array;

    abstract protected function failureTransport(): InMemoryTransport;

    abstract protected function retryStrategy(): RetryStrategyInterface;

    /**
     * Makes every write to the host queue and to the failure transport throw
     * until the end of the test.
     */
    abstract protected function failQueueWrites(): void;

    /**
     * Whether the last {@see self::runTask()} acked or rejected the envelope of
     * its task.
     */
    abstract protected function originalWasSettled(): bool;

    /**
     * The `critical` lines the fallback logger wrote.
     *
     * @return list<string>
     */
    abstract protected function criticalLog(): array;

    private function runTaskCatching(Envelope $envelope): ?Throwable
    {
        try {
            $this->runTask($envelope);
        } catch (Throwable $throwable) {
            return $throwable;
        }

        return null;
    }

    /**
     * The first attempt count the retry strategy refuses for a plain failure.
     */
    private function attemptsTheStrategyRefuses(ConformanceCommand $message): int
    {
        for ($attempts = 0; $attempts < 1000; ++$attempts) {
            $envelope = new Envelope($message, [new RedeliveryStamp($attempts)]);

            if (!$this->retryStrategy()->isRetryable($envelope, new RuntimeException('conformance: fail'))) {
                return $attempts;
            }
        }

        $this->fail('The retry strategy never refuses a retry, so a failure is never spent.');
    }
}
