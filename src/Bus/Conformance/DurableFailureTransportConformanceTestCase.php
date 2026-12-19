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

use Middag\Framework\Bus\Transport\DurableFailureTransportFactoryInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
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
 * - keeps it when a retry fails: the worker sends the message again and then
 *   rejects the copy it was retrying, and the message is still listed once.
 *
 * The hooks build the transport over a store the test owns. A transport that
 * keeps only messages it can resolve (the failure of a job, say) overrides
 * {@see self::failedEnvelope()} to build one, and {@see self::valueOf()} to
 * read the value back.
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
        $transport = $this->createFailureTransport();
        $transport->send($this->failedEnvelope('found'));

        $id = $this->idOf($this->only($transport));

        $found = $this->reopenFailureTransport()->find($id);

        self::assertNotNull($found, 'find() returns the failure listed under that id');
        self::assertSame('found', $this->valueOf($found));
        self::assertNull($transport->find($this->unknownId()), 'find() returns null for an id the transport never gave');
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

        // The order of the worker when the retry fails: the message goes back
        // to the failure transport, then the copy it was retrying is rejected.
        $transport->send($retried->with(new ErrorDetailsStamp(RuntimeException::class, 0, 'failed again')));
        $transport->reject($retried);

        $reopened = $this->reopenFailureTransport();
        self::assertSame(['again'], $this->sortedValues($this->listed($reopened)), 'a retry that fails keeps the failure, listed once');
        self::assertSame(1, $reopened->getMessageCount());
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
     * The envelope the failure listener sends: a message that failed on the
     * `async` transport, carrying `$value`.
     */
    protected function failedEnvelope(string $value): Envelope
    {
        return new Envelope(new ConformanceCommand($value, ConformanceCommand::FAIL), [
            new SentToFailureTransportStamp('async'),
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
