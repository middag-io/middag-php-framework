<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Transport;

use Generator;
use LogicException;
use Middag\Framework\Bus\Contract\DeliveryTimeInterface;
use Middag\Framework\Bus\Schedule\DeclarationStamp;
use Middag\Framework\Bus\Schedule\QueuedTurns;
use Middag\Framework\Bus\Schedule\ScheduleTurns;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\Transport\CloseableTransportInterface;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Generator\MessageGeneratorInterface;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;

/**
 * Symfony's transport of a schedule, where each schedule has one run at a time
 * (FW-008, Scheduler). The turn is taken before the message leaves, and ends
 * when the worker says that the work ended, well or not. When the work was sent to
 * a queue, {@see QueuedTurns} keeps the turn from there.
 *
 * Each reading gives one run. A worker of symfony/messenger 8 reads everything
 * that this transport has before it handles the first, so with more than one the
 * others would keep their turn while they wait, and would be lost with a worker
 * that stops before them.
 *
 * A time that comes while another run has the turn is skipped, with a notice,
 * and does not wait in line.
 *
 * @internal
 */
final class ScheduleTransport extends SchedulerTransport implements CloseableTransportInterface, KeepaliveReceiverInterface
{
    /** What is due and was not read yet, kept from one reading to the next. */
    private ?Generator $due = null;

    /** The time of the last run that left. A task may give more than one message for it. */
    private ?MessageContext $last = null;

    /** @var array<string, true> the schedules whose run did not end */
    private array $inHand = [];

    public function __construct(
        MessageGeneratorInterface $generator,
        private readonly string $name,
        private readonly ?ScheduleTurns $turns,
        private readonly LoggerInterface $logger,
        private readonly ?QueuedTurns $queued = null,
    ) {
        parent::__construct($generator);
    }

    public function get(): iterable
    {
        if (!$this->turns instanceof ScheduleTurns) {
            throw new LogicException(sprintf('The schedule "%s" does not start: the application does not say where to keep its turn and its state. Pass "schedule: new ScheduleOptions($lock, $state)" to StandaloneApp::create(), with a LockFactory of symfony/lock and a cache that a deploy does not empty.', $this->name));
        }

        do {
            $isNew = !$this->due instanceof Generator;

            if ($isNew) {
                $this->due = $this->allThatIsDue();
            } else {
                // Only now the run before is remembered as done, as in Symfony.
                $this->due->next();
            }

            for (; $this->due->valid(); $this->due->next()) {
                $envelope = $this->due->current();

                if ($this->takesTheTurn($envelope)) {
                    return $this->untilTheWorkerLeaves($envelope);
                }
            }

            $this->due = null;
        } while (!$isNew);

        return [];
    }

    public function ack(Envelope $envelope): void
    {
        $this->end(self::scheduleOf($envelope));
    }

    public function reject(Envelope $envelope): void
    {
        $this->end(self::scheduleOf($envelope));
    }

    /**
     * The worker ended. A run that it left with no answer, as when a listener
     * stops the worker with an error, gives its turn back here.
     */
    public function close(): void
    {
        foreach (array_keys($this->inHand) as $schedule) {
            $this->end($schedule);
        }

        $this->due = null;
        $this->last = null;
    }

    /**
     * {@see DeliveryTimeInterface} and the alarm of the worker reach the turn of
     * the run in hand, which then lasts a whole turn from now at least. The alarm
     * says only the seconds until the next one, which is no margin.
     */
    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $this->turns?->extend(self::scheduleOf($envelope), max((float) $seconds, ScheduleTurns::SECONDS));
    }

    /**
     * The declaration of a `#[RecurringCommand]`, which a run by hand names too;
     * for any other task, its id in the schedule.
     */
    private static function scheduleOf(Envelope $envelope): string
    {
        $message = $envelope->getMessage();
        $inner = $message instanceof RedispatchMessage && $message->envelope instanceof Envelope ? $message->envelope : $envelope;
        $declaration = $inner->last(DeclarationStamp::class);

        if ($declaration instanceof DeclarationStamp) {
            return $declaration->id;
        }

        $context = $envelope->last(ScheduledStamp::class)?->messageContext;

        return $context === null ? $message::class : $context->name . '.' . $context->id;
    }

    /**
     * @return Generator<int, Envelope>
     */
    private function allThatIsDue(): Generator
    {
        yield from parent::get();
    }

    /**
     * Before it had `close()`, a worker of symfony/messenger 7.4 ended without a
     * word. It reads one run at a time, so one that ends does not come back to
     * this reading, and that closes the transport.
     *
     * @return Generator<int, Envelope>
     */
    private function untilTheWorkerLeaves(Envelope $envelope): Generator
    {
        $cameBack = false;

        try {
            yield $envelope;
            $cameBack = true;
        } finally {
            if (!$cameBack) {
                $this->close();
            }
        }
    }

    private function takesTheTurn(Envelope $envelope): bool
    {
        $schedule = self::scheduleOf($envelope);
        $context = $envelope->last(ScheduledStamp::class)?->messageContext;

        // The turn first: who has it knows that no other run is about to end.
        if (!$this->turns?->take($schedule)) {
            $this->skipped($envelope);

            return false;
        }

        if ($this->queued?->isTaken($schedule) || ($context !== null && $context !== $this->last && $this->turns->covered($schedule, $context->triggeredAt))) {
            $this->turns->forgo($schedule);
            $this->skipped($envelope);

            return false;
        }

        $this->last = $context;
        $this->inHand[$schedule] = true;

        return true;
    }

    private function end(string $schedule): void
    {
        unset($this->inHand[$schedule]);
        $this->queued?->abandon($schedule);
        $this->turns?->release($schedule);
    }

    private function skipped(Envelope $envelope): void
    {
        $message = $envelope->getMessage();
        $message = $message instanceof RedispatchMessage ? Envelope::wrap($message->envelope)->getMessage() : $message;

        $this->logger->warning('A run of {command} in the schedule {schedule} was skipped: the one before did not end in time.', [
            'command' => $message::class,
            'schedule' => $this->name,
            'due' => $envelope->last(ScheduledStamp::class)?->messageContext->triggeredAt->format(DATE_ATOM),
        ]);
    }
}
