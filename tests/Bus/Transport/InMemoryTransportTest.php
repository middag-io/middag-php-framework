<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Transport;

use Middag\Framework\Bus\Contract\TransportInterface;
use Middag\Framework\Bus\Transport\InMemoryTransport;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport as SymfonyInMemoryTransport;
use Symfony\Contracts\Service\ResetInterface;

/**
 * InMemoryTransport follows Symfony Messenger's in-memory transport contract.
 *
 * @internal
 */
#[CoversClass(InMemoryTransport::class)]
final class InMemoryTransportTest extends TestCase
{
    #[Test]
    public function itIsSymfonysInMemoryTransportBehindTheFrameworkSeam(): void
    {
        $transport = new InMemoryTransport();

        self::assertInstanceOf(TransportInterface::class, $transport);
        self::assertInstanceOf(SymfonyInMemoryTransport::class, $transport);
        self::assertInstanceOf(ResetInterface::class, $transport);
    }

    #[Test]
    public function sendStampsATransportMessageId(): void
    {
        $transport = new InMemoryTransport();

        $first = $transport->send(new Envelope(new RecordCommand('one')));
        $second = $transport->send(new Envelope(new RecordCommand('two')));

        self::assertSame(1, $first->last(TransportMessageIdStamp::class)?->getId());
        self::assertSame(2, $second->last(TransportMessageIdStamp::class)?->getId());
        self::assertCount(2, iterator_to_array($transport->get()));
    }

    #[Test]
    public function aDelayedMessageIsReturnedOnlyOnceItIsDue(): void
    {
        $clock = new MockClock();
        $transport = new InMemoryTransport(clock: $clock);

        $transport->send(new Envelope(new RecordCommand('now')));
        $transport->send(new Envelope(new RecordCommand('later'), [new DelayStamp(5_000)]));

        self::assertSame(['now'], $this->values($transport));

        $clock->sleep(5.001);

        self::assertSame(['now', 'later'], $this->values($transport));
    }

    #[Test]
    public function ackAndRejectRemoveTheMessageByItsId(): void
    {
        $transport = new InMemoryTransport();

        $acked = $transport->send(new Envelope(new RecordCommand('acked')));
        $rejected = $transport->send(new Envelope(new RecordCommand('rejected')));
        $transport->send(new Envelope(new RecordCommand('kept')));

        // A different envelope object with the same id removes the message.
        $transport->ack(new Envelope(new RecordCommand('acked'), [new TransportMessageIdStamp(1)]));
        $transport->reject($rejected);

        self::assertSame(['kept'], $this->values($transport));
        self::assertCount(1, $transport->getAcknowledged());
        self::assertCount(1, $transport->getRejected());
        self::assertCount(3, $transport->getSent());
        self::assertSame(1, $acked->last(TransportMessageIdStamp::class)?->getId());
    }

    #[Test]
    public function ackWithoutATransportMessageIdIsALogicException(): void
    {
        $transport = new InMemoryTransport();

        $this->expectException(LogicException::class);

        $transport->ack(new Envelope(new RecordCommand('unknown')));
    }

    #[Test]
    public function rejectWithoutATransportMessageIdIsALogicException(): void
    {
        $transport = new InMemoryTransport();

        $this->expectException(LogicException::class);

        $transport->reject(new Envelope(new RecordCommand('unknown')));
    }

    #[Test]
    public function resetClearsTheQueueAndTheHistory(): void
    {
        $transport = new InMemoryTransport();
        $transport->ack($transport->send(new Envelope(new RecordCommand('one'))));
        $transport->send(new Envelope(new RecordCommand('two')));

        $transport->reset();

        self::assertSame([], iterator_to_array($transport->get()));
        self::assertSame([], $transport->getSent());
        self::assertSame([], $transport->getAcknowledged());
        self::assertSame([], $transport->getRejected());
    }

    /**
     * @return list<string>
     */
    private function values(InMemoryTransport $transport): array
    {
        $values = [];

        foreach ($transport->get() as $envelope) {
            $message = $envelope->getMessage();
            self::assertInstanceOf(RecordCommand::class, $message);
            $values[] = $message->value;
        }

        return $values;
    }
}
