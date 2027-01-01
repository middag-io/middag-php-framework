<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Conformance;

use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Transport\DurableFailureTransportFactoryInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The durable failure transport conformance kit: every transport a
 * {@see DurableFailureTransportFactoryInterface} creates passes it, in the
 * suite of the library or plugin that ships the factory.
 *
 * A failure transport is what `messenger:failed:show`, `messenger:failed:retry`
 * and `messenger:failed:remove` read, so the kit drives it the way those
 * commands and the worker do. It asserts that the transport:
 *
 * - lists and counts a message it was sent, with a {@see TransportMessageIdStamp};
 * - still lists it from a new transport over the same store (durable);
 * - finds it by the listed id, and finds nothing for an id it never gave;
 * - forgets it on `reject()` (`messenger:failed:remove`) and on `ack()` (a
 *   retry that succeeded);
 * - keeps it when a retry fails with retries left: Symfony's retry listener
 *   sends the message again, with a `DelayStamp` and a `RedeliveryStamp`, and
 *   the worker then acks the copy it was retrying. The message is found by the
 *   id `send()` returned, and listed at most once;
 * - keeps it when a retry fails for good: the framework sends the message again
 *   and the worker then rejects the copy it was retrying, as many times as
 *   somebody repeats it;
 * - comes from a factory whose `supports()` accepts its own durable scheme and
 *   whose `createTransport()` builds a transport of this contract.
 *
 * A transport may claim the rows it reads until it ends, as one process
 * holds them; the kit lets the transport that listed a failure end before
 * another one finds it by id.
 *
 * The hooks build the factory and the transport over a store the test owns.
 * A transport that keeps only messages it can resolve (the failure of a job,
 * say) overrides {@see self::failedEnvelope()} to build one, and
 * {@see self::valueOf()} to read the value back.
 *
 * @api
 */
abstract class DurableFailureTransportConformanceTestCase extends TestCase
{
    #[Test]
    final public function aSentFailureIsListedAndCounted(): void
    {
        $transport = $this->createFailureTransport();
        $transport->send($this->failedEnvelope('a'));
        $transport->send($this->failedEnvelope('b'));

        $listed = $this->listed($transport);

        self::assertSame(['a', 'b'], $this->sortedValues($listed));
        self::assertSame(2, $transport->getMessageCount());

        foreach ($listed as $envelope) {
            self::assertNotNull($this->idOf($envelope), 'a listed failure carries a TransportMessageIdStamp');
        }
    }

    #[Test]
    final public function aFailureOutlivesTheTransportThatKeptIt(): void
    {
        $this->createFailureTransport()->send($this->failedEnvelope('kept'));

        $reopened = $this->reopenFailureTransport();

        self::assertSame(['kept'], $this->sortedValues($this->listed($reopened)), 'a new transport over the same store lists the failure');
        self::assertSame(1, $reopened->getMessageCount());
    }

    #[Test]
    final public function aListedFailureIsFoundByItsId(): void
    {
        // messenger:failed:show lists in one process and messenger:failed:retry
        // finds in another: the transport that listed ends first, so a
        // transport that claims the rows it reads releases them.
        $id = (function (): mixed {
            $transport = $this->createFailureTransport();
            $transport->send($this->failedEnvelope('found'));

            return $this->idOf($this->only($transport));
        })();

        $reopened = $this->reopenFailureTransport();
        $found = $reopened->find($id);

        self::assertNotNull($found, 'find() returns the failure listed under that id');
        self::assertSame('found', $this->valueOf($found));
        self::assertNull($reopened->find($this->unknownId()), 'find() returns null for an id the transport never gave');
    }

    #[Test]
    final public function rejectForgetsTheFailure(): void
    {
        $transport = $this->createFailureTransport();
        $transport->send($this->failedEnvelope('removed'));

        $envelope = $this->only($transport);

        $transport->reject($envelope);

        $this->assertEmptyStore($transport, $this->idOf($envelope));
    }

    #[Test]
    final public function ackForgetsTheFailure(): void
    {
        $transport = $this->createFailureTransport();
        $transport->send($this->failedEnvelope('retried'));

        $envelope = $this->only($transport);

        $transport->ack($envelope);

        $this->assertEmptyStore($transport, $this->idOf($envelope));
    }

    #[Test]
    final public function aFailedRetryKeepsTheFailure(): void
    {
        $transport = $this->createFailureTransport();
        $transport->send($this->failedEnvelope('again'));

        $retried = $this->only($transport);

        // The order of Symfony when the retry fails with retries left: the
        // retry listener sends the message back to the failure transport with
        // its delay, then the worker acks the copy it was retrying.
        $resent = $transport->send($retried->with(
            new DelayStamp(1000),
            new RedeliveryStamp(1),
            new ErrorDetailsStamp(RuntimeException::class, 0, 'failed again'),
        ));
        $transport->ack($retried);

        $reopened = $this->reopenFailureTransport();
        $found = $reopened->find($this->idOf($resent));

        self::assertNotNull($found, 'a retry that fails keeps the failure, found by the id send() returned');
        self::assertSame('again', $this->valueOf($found));
        self::assertLessThanOrEqual(1, \count($this->listed($reopened)), 'the copy that was retried is not listed beside the one sent again');
        self::assertLessThanOrEqual(1, $reopened->getMessageCount());
    }

    #[Test]
    final public function aRetryThatFailsForGoodKeepsTheFailure(): void
    {
        $transport = $this->createFailureTransport();
        $transport->send($this->failedEnvelope('refused'));
        $retried = $this->only($transport);

        // Past any count of retries, and with a failure that is not tried
        // again: the message goes back, and the worker rejects its copy.
        foreach ([4, 5] as $attempt) {
            $resent = $transport->send($retried->with(
                new DelayStamp(1000),
                new RedeliveryStamp($attempt),
                new ErrorDetailsStamp(RuntimeException::class, 0, 'refused again'),
            ));
            $transport->reject($retried);

            $transport = $this->reopenFailureTransport();
            $retried = $transport->find($this->idOf($resent));

            self::assertNotNull($retried, 'what failed is still there after it is repeated and fails for good');
            self::assertSame('refused', $this->valueOf($retried));
            self::assertLessThanOrEqual(1, \count($this->listed($transport)));
        }
    }

    #[Test]
    final public function theFactoryBuildsTheTransportForItsScheme(): void
    {
        $factory = $this->createFactory();
        $dsn = $this->dsn();

        $scheme = $factory::durableScheme();

        self::assertMatchesRegularExpression('#^[a-z][a-z0-9+.-]*://$#', $scheme, 'the durable scheme is lowercase, starts with a letter and ends in ://');
        self::assertTrue(str_starts_with($dsn, $scheme), 'the DSN of the kit is one of the durable scheme');
        self::assertTrue($factory->supports($dsn, []), 'the factory supports a DSN of the scheme it declares durable');

        $transport = $factory->createTransport($dsn, ['transport_name' => 'failed'], new CommandSerializer());

        self::assertInstanceOf(ListableReceiverInterface::class, $transport);
        self::assertInstanceOf(MessageCountAwareInterface::class, $transport);
    }

    /**
     * A transport over a new, empty store: the first call of each case.
     */
    abstract protected function createFailureTransport(): ListableReceiverInterface&MessageCountAwareInterface&TransportInterface;

    /**
     * A new transport over the store the last {@see self::createFailureTransport()}
     * created, as another process would build it.
     */
    abstract protected function reopenFailureTransport(): ListableReceiverInterface&MessageCountAwareInterface&TransportInterface;

    /**
     * The factory of the transport, built with what it needs.
     *
     * @return DurableFailureTransportFactoryInterface<TransportInterface>
     */
    abstract protected function createFactory(): DurableFailureTransportFactoryInterface;

    /**
     * A DSN the composition would declare for this transport, of the factory's durable scheme.
     */
    abstract protected function dsn(): string;

    /**
     * The envelope the failure listener sends: a message that failed on the
     * `async` transport, carrying `$value`, with the stamps Symfony adds.
     */
    protected function failedEnvelope(string $value): Envelope
    {
        return new Envelope(new ConformanceCommand($value, ConformanceCommand::FAIL), [
            new SentToFailureTransportStamp('async'),
            new DelayStamp(0),
            new RedeliveryStamp(0),
            new ErrorDetailsStamp(RuntimeException::class, 0, 'conformance failure ' . $value),
        ]);
    }

    /**
     * The value {@see self::failedEnvelope()} put in the message.
     */
    protected function valueOf(Envelope $envelope): string
    {
        $message = $envelope->getMessage();
        self::assertInstanceOf(ConformanceCommand::class, $message);

        return $message->value;
    }

    /**
     * An id the transport never gave, for the not-found case.
     */
    protected function unknownId(): mixed
    {
        return '999999999';
    }

    /**
     * @return list<Envelope>
     */
    private function listed(ListableReceiverInterface $transport): array
    {
        return iterator_to_array($transport->all(), false);
    }

    private function only(ListableReceiverInterface $transport): Envelope
    {
        $listed = $this->listed($transport);
        self::assertCount(1, $listed, 'the transport lists the one failure it was sent');

        return $listed[0];
    }

    private function idOf(Envelope $envelope): mixed
    {
        return $envelope->last(TransportMessageIdStamp::class)?->getId();
    }

    /**
     * @param list<Envelope> $envelopes
     *
     * @return list<string>
     */
    private function sortedValues(array $envelopes): array
    {
        $values = array_map($this->valueOf(...), $envelopes);
        sort($values);

        return $values;
    }

    private function assertEmptyStore(ListableReceiverInterface&MessageCountAwareInterface&TransportInterface $transport, mixed $id): void
    {
        $reopened = $this->reopenFailureTransport();

        self::assertSame([], $this->listed($reopened), 'a settled failure is no longer listed');
        self::assertSame(0, $reopened->getMessageCount());
        self::assertNull($reopened->find($id), 'a settled failure is no longer found');
        self::assertSame(0, $transport->getMessageCount());
    }
}
