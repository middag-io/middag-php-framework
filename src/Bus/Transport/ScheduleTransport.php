<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Transport;

use LogicException;
use Middag\Framework\Bus\Contract\DeliveryTimeInterface;
use Middag\Framework\Bus\Schedule\DeclarationStamp;
use Middag\Framework\Bus\Schedule\ScheduleTurns;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Scheduler\Generator\MessageGeneratorInterface;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;

/**
 * Symfony's transport of a schedule, where each schedule has one run at a time
 * (FW-008, Scheduler). The worker handles a message before it asks for the next
 * one, so the turn is taken before the message leaves and ends when the worker
 * comes back.
 *
 * A time that comes while another run has the turn is skipped, with a notice,
 * and does not wait in line.
 *
 * @internal
 */
final class ScheduleTransport extends SchedulerTransport implements KeepaliveReceiverInterface
{
    public function __construct(
        MessageGeneratorInterface $generator,
        private readonly string $name,
        private readonly ?ScheduleTurns $turns,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($generator);
    }

    public function get(): iterable
    {
        if (!$this->turns instanceof ScheduleTurns) {
            throw new LogicException(sprintf('The schedule "%s" does not start: the application does not say where to keep its turn and its state. Pass "schedule: new ScheduleOptions($lock, $state)" to StandaloneApp::create(), with a LockFactory of symfony/lock and a cache that a deploy does not empty.', $this->name));
        }

        foreach (parent::get() as $envelope) {
            $schedule = self::scheduleOf($envelope);
            $due = $envelope->last(ScheduledStamp::class)?->messageContext->triggeredAt;

            // The turn first: who has it knows that no other run is about to end.
            if (!$this->turns->take($schedule)) {
                $this->skipped($envelope);

                continue;
            }

            if ($due !== null && $this->turns->covered($schedule, $due)) {
                $this->turns->forgo($schedule);
                $this->skipped($envelope);

                continue;
            }

            try {
                yield $envelope;
            } finally {
                $this->turns->release($schedule);
            }
        }
    }

    /**
     * {@see DeliveryTimeInterface} reaches the turn of the run in hand.
     */
    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $this->turns?->extend(self::scheduleOf($envelope), $seconds ?? ScheduleTurns::SECONDS);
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
