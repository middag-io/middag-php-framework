<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Support;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Transport\DeliveryClaim;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * Who may finish a message of `doctrine://`: the worker that holds it now, and
 * not one that took it before and lost it to the `redeliver_timeout`. The same
 * cases run on SQLite and, in the database matrix, on each server.
 *
 * Two transports over one connection stand for two workers. The time that passes
 * is the `delivered_at` of the row, moved to the past.
 *
 * @internal
 */
trait DeliveryClaimCases
{
    private const string TABLE = 'middag_claim_queue';

    private const string LONG_AGO = '2000-01-01 00:00:00';

    #[Test]
    public function aLateAcknowledgementLeavesTheMessageToTheWorkerThatHoldsIt(): void
    {
        [$late, $lateEnvelope, $holder, $heldEnvelope] = $this->messageTakenByASecondWorker();

        $late->ack($lateEnvelope);
        self::assertSame(1, $this->rows('default'), 'The late worker removed the message of the other one.');

        $holder->ack($heldEnvelope);
        self::assertSame(0, $this->rows('default'));
    }

    #[Test]
    public function aLateRejectionLeavesTheMessageToTheWorkerThatHoldsIt(): void
    {
        [$late, $lateEnvelope, $holder, $heldEnvelope] = $this->messageTakenByASecondWorker();

        $late->reject($lateEnvelope);
        self::assertSame(1, $this->rows('default'), 'The late worker removed the message of the other one.');

        $holder->reject($heldEnvelope);
        self::assertSame(0, $this->rows('default'));
    }

    /**
     * Symfony sends the retry, or the copy for the failure transport, before it
     * rejects the message. From a worker that lost it, that is a second message.
     */
    #[Test]
    public function aLateFailureSendsNoCopyOfTheMessage(): void
    {
        [$late, $lateEnvelope, $holder, $heldEnvelope] = $this->messageTakenByASecondWorker();

        $late->send($lateEnvelope->with(new RedeliveryStamp(1)));
        $this->worker('failed')->send($lateEnvelope->with(new RedeliveryStamp(0)));
        self::assertSame(1, $this->rows('default'), 'The late worker sent a second message.');
        self::assertSame(0, $this->rows('failed'), 'The late worker declared the message failed.');

        $holder->send($heldEnvelope->with(new RedeliveryStamp(1)));
        self::assertSame(2, $this->rows('default'), 'The worker that holds it sends the retry.');
    }

    #[Test]
    public function aLateKeepaliveDoesNotTakeTheMessageBack(): void
    {
        $worker = $this->worker();
        $envelope = $this->take($worker, send: true);
        $this->timePasses();

        $worker->keepalive($envelope);

        self::assertStringStartsWith(self::LONG_AGO, (string) $this->dbal()->fetchOne('SELECT delivered_at FROM ' . self::TABLE));
    }

    #[Test]
    public function aMessageKeptAliveIsStillFinishedByItsWorker(): void
    {
        $worker = $this->worker();
        $envelope = $this->take($worker, send: true);

        // The column holds seconds: the keepalive has to write another one.
        usleep(1_100_000);
        $worker->keepalive($envelope);
        $worker->ack($envelope);

        self::assertSame(0, $this->rows('default'));
    }

    #[Test]
    public function aMessageIsKeptForLongerThanTheRedeliverTimeoutAndNeverForLess(): void
    {
        $worker = $this->worker();
        $envelope = $this->take($worker, send: true);
        $until = fn (): string => (string) $this->dbal()->fetchOne('SELECT delivered_at FROM ' . self::TABLE);

        $worker->keepalive($envelope, 7200);
        $held = $until();
        self::assertGreaterThan((new DateTimeImmutable('+3500 seconds', new DateTimeZone('UTC')))->format('Y-m-d H:i:s'), $held);

        $worker->keepalive($envelope, 7200);
        $worker->keepalive($envelope, 60);
        $worker->keepalive($envelope);
        self::assertGreaterThanOrEqual($held, $until());

        $worker->ack($envelope);
        self::assertSame(0, $this->rows('default'));
    }

    /**
     * The queue is in the database of the application, so a transaction that is
     * undone takes the new time back with it. The work that ended stays ended.
     */
    #[Test]
    #[DataProvider('settlements')]
    public function moreTimeThatATransactionUndoesLeavesTheMessageWithItsWorker(string $settle): void
    {
        $worker = $this->worker();
        $envelope = $this->take($worker, send: true);

        $this->dbal()->beginTransaction();
        $worker->keepalive($envelope, 7200);
        $worker->keepalive($envelope, 9000);
        $this->dbal()->rollBack();

        $worker->{$settle}($envelope);

        self::assertSame(0, $this->rows('default'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function settlements(): iterable
    {
        yield 'the work ended' => ['ack'];

        yield 'the work failed' => ['reject'];
    }

    #[Test]
    public function moreTimeCanBeAskedAgainAfterATransactionUndidIt(): void
    {
        $worker = $this->worker();
        $envelope = $this->take($worker, send: true);
        $this->dbal()->beginTransaction();
        $worker->keepalive($envelope, 7200);
        $this->dbal()->rollBack();

        $worker->keepalive($envelope, 7200);

        $until = (string) $this->dbal()->fetchOne('SELECT delivered_at FROM ' . self::TABLE);
        self::assertGreaterThan((new DateTimeImmutable('+3500 seconds', new DateTimeZone('UTC')))->format('Y-m-d H:i:s'), $until);
    }

    #[Test]
    public function aWorkerWhoseTimeWasUndoneDoesNotTakeTheMessageFromTheNextOne(): void
    {
        $late = $this->worker();
        $lateEnvelope = $this->take($late, send: true);
        $this->dbal()->beginTransaction();
        $late->keepalive($lateEnvelope, 7200);
        $this->dbal()->rollBack();
        $this->timePasses();
        usleep(1_100_000);
        $holder = $this->worker();
        $this->take($holder);

        $late->ack($lateEnvelope);

        self::assertSame(1, $this->rows('default'));
    }

    #[Test]
    public function aSecondDeliveryIsToldFromTheFirst(): void
    {
        [, $first, , $second] = $this->messageTakenByASecondWorker();

        self::assertFalse($first->last(DeliveryClaim::class)?->redelivered);
        self::assertTrue($second->last(DeliveryClaim::class)?->redelivered);
    }

    /**
     * Symfony's own message: with that interval another worker takes the
     * message before the first keepalive.
     */
    #[Test]
    public function aKeepaliveSlowerThanTheRedeliverTimeoutIsToldWhenItComesTooLate(): void
    {
        $worker = $this->worker();
        $envelope = $this->take($worker, send: true);
        $this->timePasses();

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('cannot be smaller than the keepalive interval');

        $worker->keepalive($envelope, 3601);
    }

    /**
     * The bridge's receiver looks at the previous exception to decide whether to
     * try the acknowledgement again.
     */
    #[Test]
    public function aFailureOfTheDatabaseKeepsItsCause(): void
    {
        $worker = $this->worker();
        $envelope = $this->take($worker, send: true);
        $this->dbal()->executeStatement('DROP TABLE ' . self::TABLE);

        try {
            $worker->ack($envelope);
            self::fail('The acknowledgement reported no failure.');
        } catch (TransportException $transportException) {
            self::assertInstanceOf(DbalException::class, $transportException->getPrevious());
        }
    }

    /**
     * `messenger:failed:retry <id>` and `messenger:failed:remove` read by id and
     * hold no delivery.
     */
    #[Test]
    public function aMessageReadByIdIsRemoved(): void
    {
        $this->take($this->worker(), send: true);
        $operator = $this->worker();
        $envelope = $operator->find($this->dbal()->fetchOne('SELECT id FROM ' . self::TABLE));
        self::assertInstanceOf(Envelope::class, $envelope);

        $operator->reject($envelope);

        self::assertSame(0, $this->rows('default'));
    }

    abstract private function dbal(): Connection;

    /**
     * @return array{DoctrineTransport, Envelope, DoctrineTransport, Envelope}
     */
    private function messageTakenByASecondWorker(): array
    {
        $late = $this->worker();
        $lateEnvelope = $this->take($late, send: true);
        $this->timePasses();
        // The column holds seconds, and a redelivery is at least one later.
        usleep(1_100_000);
        $holder = $this->worker();

        return [$late, $lateEnvelope, $holder, $this->take($holder)];
    }

    private function worker(string $queue = 'default'): DoctrineTransport
    {
        $transport = (new DoctrineTransportFactory($this->dbal()))->createTransport('doctrine://default?table_name=' . self::TABLE . '&queue_name=' . $queue, [], new CommandSerializer());
        self::assertInstanceOf(DoctrineTransport::class, $transport);

        return $transport;
    }

    private function take(DoctrineTransport $worker, bool $send = false): Envelope
    {
        if ($send) {
            $worker->send(new Envelope(new RecordCommand('x')));
        }

        $envelopes = [...$worker->get()];
        self::assertCount(1, $envelopes);

        return $envelopes[0];
    }

    private function timePasses(): void
    {
        $this->dbal()->executeStatement('UPDATE ' . self::TABLE . ' SET delivered_at = ? WHERE delivered_at IS NOT NULL', [self::LONG_AGO]);
    }

    private function rows(string $queue): int
    {
        return (int) $this->dbal()->fetchOne('SELECT COUNT(*) FROM ' . self::TABLE . ' WHERE queue_name = ?', [$queue]);
    }
}
