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

use Middag\Framework\Bus\Context\FirstDispatchStamp;
use Middag\Framework\Bus\Worker\WorkerFactory;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The host receiver conformance kit (FW-008, Host contract, part 2): every
 * host adapter that drains its own queue per tick (a Moodle scheduled task, an
 * Action Scheduler action) extends this class in its own test suite and
 * supplies its receiver through the abstract hooks.
 *
 * Each case runs a tick the way the host entry point does: a new Worker from
 * {@see WorkerFactory::run()} over the receiver,
 * with `stopWhenIdle`, the framework's bus stack, and Symfony's own retry and
 * failure listeners over an in-memory failure transport. The kit asserts that
 * the receiver:
 *
 * - yields due messages and nothing else, so a tick drains the queue and exits;
 * - does not yield a message whose delay has not passed;
 * - lets Symfony's retry listener send a failed message back to the host queue,
 *   with the original removed, and lets the failure listener take an
 *   unrecoverable one;
 * - keeps the instant of the first dispatch, from which the total time counts;
 * - rejects an undecodable row itself, logs it with the transport name, does
 *   not yield it and does not stop the tick;
 * - removes the message from the host queue on `ack()` and on `reject()`.
 *
 * The retries are sent through the same object, so the hook returns the host
 * transport, a {@see TransportInterface} (receiver and sender). The hooks are the
 * four factories of FW-008 plus {@see self::loggedMessages()}, which the
 * poison-row case needs to see what the receiver logged.
 *
 * @api
 */
abstract class HostReceiverConformanceTestCase extends TestCase
{
    protected function setUp(): void
    {
        ConformanceCommandHandler::reset();
    }

    #[Test]
    final public function aTickDrainsTheQueueAndExits(): void
    {
        $receiver = $this->createReceiver();

        foreach (['a', 'b', 'c'] as $value) {
            $this->enqueue(new Envelope(new ConformanceCommand($value)));
        }

        $this->tick($receiver);

        $this->assertSame(['a', 'b', 'c'], $this->sorted(ConformanceCommandHandler::$handled));
        $this->assertSame(0, $this->pendingCount(), 'a drained queue is empty');
    }

    #[Test]
    final public function aDelayedMessageIsNotYieldedEarly(): void
    {
        $receiver = $this->createReceiver();
        $this->enqueue(new Envelope(new ConformanceCommand('later')), 600_000);

        $this->assertSame([], iterator_to_array($receiver->get(), false), 'the receiver yielded a message that is not due');

        $this->tick($receiver);

        $this->assertSame([], ConformanceCommandHandler::$handled);
        $this->assertSame(1, $this->pendingCount(), 'a message that is not due stays queued');
    }

    #[Test]
    final public function aFailedMessageIsRetriedThroughTheWorkerFactory(): void
    {
        $receiver = $this->createReceiver();
        $this->enqueue(new Envelope(new ConformanceCommand('flaky', ConformanceCommand::FAIL)));

        $wiring = $this->tick($receiver);

        $this->assertSame(['flaky'], ConformanceCommandHandler::$handled, 'the retry is delayed, so it does not run in the same tick');
        $this->assertSame(1, $this->pendingCount(), 'the original left the queue and the retry is queued with its delay');
        $this->assertSame([], $wiring->failureTransport->getSent(), 'a retryable failure does not reach the failure transport');
    }

    #[Test]
    final public function aMessageKeepsTheInstantOfItsFirstDispatch(): void
    {
        $receiver = $this->createReceiver();
        $this->enqueue(new Envelope(new ConformanceCommand('first'), [new FirstDispatchStamp(1_000_000)]));

        $yielded = iterator_to_array($receiver->get(), false);

        $this->assertCount(1, $yielded);
        $this->assertSame(1_000_000, $yielded[0]->last(FirstDispatchStamp::class)?->at(), 'the total time of the work is counted from the first dispatch, so the queue keeps it');
    }

    #[Test]
    final public function anUnrecoverableMessageReachesTheFailureTransport(): void
    {
        $receiver = $this->createReceiver();
        $this->enqueue(new Envelope(new ConformanceCommand('doomed', ConformanceCommand::UNRECOVERABLE)));

        $wiring = $this->tick($receiver);

        $this->assertSame(['doomed'], ConformanceCommandHandler::$handled);
        $this->assertSame(0, $this->pendingCount(), 'the failed message left the host queue');

        $failed = $wiring->failureTransport->getSent();

        $this->assertCount(1, $failed);
        $this->assertInstanceOf(ErrorDetailsStamp::class, $failed[0]->last(ErrorDetailsStamp::class));
    }

    #[Test]
    final public function aPoisonRowIsRejectedAndLoggedAndTheTickGoesOn(): void
    {
        $receiver = $this->createReceiver();
        $this->insertUndecodableRow();
        $this->enqueue(new Envelope(new ConformanceCommand('after')));

        $this->tick($receiver);

        $this->assertSame(['after'], ConformanceCommandHandler::$handled, 'the poison row did not stop the tick');
        $this->assertSame(0, $this->pendingCount(), 'the poison row was removed from the host queue');

        $logged = implode("\n", $this->loggedMessages());

        $this->assertNotSame('', $logged, 'the poison row was not logged');
        $this->assertStringContainsString($this->transportName(), $logged, 'the log line names the transport');
    }

    #[Test]
    final public function ackAndRejectEmptyTheQueue(): void
    {
        $receiver = $this->createReceiver();
        $this->enqueue(new Envelope(new ConformanceCommand('one')));
        $this->enqueue(new Envelope(new ConformanceCommand('two')));

        // A receiver may yield one due row per call or all of them at once.
        $yielded = iterator_to_array($receiver->get(), false);

        if (count($yielded) < 2) {
            $yielded = [...$yielded, ...iterator_to_array($receiver->get(), false)];
        }

        $this->assertCount(2, $yielded, 'the receiver did not yield the two due messages');

        $receiver->ack($yielded[0]);
        $this->assertSame(1, $this->pendingCount(), 'ack() removes the message from the host queue');

        $receiver->reject($yielded[1]);
        $this->assertSame(0, $this->pendingCount(), 'reject() removes the message from the host queue');
    }

    /**
     * The host transport over an empty host queue: it yields the due rows and it
     * is the sender the retry listener sends to, so it is a {@see TransportInterface}.
     */
    abstract protected function createReceiver(): TransportInterface;

    /**
     * Puts the envelope on the host queue, due after `$delayMs` milliseconds.
     */
    abstract protected function enqueue(Envelope $envelope, int $delayMs = 0): void;

    /**
     * How many rows the host queue holds, due or not, in flight or not.
     */
    abstract protected function pendingCount(): int;

    /**
     * Puts a row on the host queue that the receiver cannot decode.
     */
    abstract protected function insertUndecodableRow(): void;

    /**
     * What the receiver logged since it was created, one string per line.
     *
     * @return list<string>
     */
    abstract protected function loggedMessages(): array;

    /**
     * The name the receiver is registered under. A host whose transport has
     * another name overrides this; the receiver logs it with a poison row.
     */
    protected function transportName(): string
    {
        return 'host';
    }

    private function tick(TransportInterface $receiver): ConformanceWiring
    {
        $wiring = ConformanceWiring::create($this->transportName(), $receiver);
        $wiring->factory->run(
            [$this->transportName() => $receiver],
            new WorkerRunOptions(timeLimit: 30, stopWhenIdle: true, sleepMicroseconds: 0),
        );

        return $wiring;
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
