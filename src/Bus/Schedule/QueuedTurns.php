<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Schedule;

use Closure;
use JsonException;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\Contract\RecurringTurnStoreInterface;
use Middag\Framework\Bus\DeliveryPolicies;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\MessageSentToTransportsEvent;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageRetriedEvent;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;
use Throwable;

/**
 * The turn of a recurring command whose run goes to a queue (FW-008, Scheduler):
 * the next run does not start while the one before waits there or runs.
 *
 * - **It starts when the run is sent,** by whoever has the turn of the process.
 *   The message carries the number of the run.
 * - **It ends when the work ends,** or fails for the last time. A run sent to more
 *   than one transport ends when the last of them does.
 * - **It ends by its time when the work is lost:** the total time of the type, 24
 *   hours at the most. Each news of the work (it was received, it is tried again)
 *   starts that time again. From the moment a worker has it, that is 1 hour at the
 *   least, like the turn of a run with no queue.
 *
 * A store that does not answer stops no work: the log says it, and the run goes on
 * with no turn.
 *
 * @api `run()`, `goesOn()` and `ended()`, for a host; the rest is internal
 */
final class QueuedTurns implements EventSubscriberInterface
{
    private const int LONGEST_SECONDS = 86_400;

    private const int RUNNING_SECONDS = 3600;

    /** @var array<string, string> the number of the run that this process is sending, by declaration */
    private array $sending = [];

    /**
     * @internal the container builds it
     */
    public function __construct(
        private readonly RecurringTurnStoreInterface $store,
        private readonly DeliveryPolicies $policies,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ClockInterface $clock = null,
    ) {}

    /**
     * Runs `$work`, unless a run of `$declaration` is in a queue or on a worker.
     * It does not take the turn of the process: {@see RecurringTurnInterface} does
     * both, and this is for who already has that one. `$work` sends
     * {@see RecurringCommandDeclaration::createEnvelope()}.
     *
     * @param Closure(): void $work
     *
     * @return bool false when that run has the turn: `$work` did not run, and does not wait
     *
     * @throws Throwable what `$work` throws, after the turn was given back
     */
    public function run(RecurringCommandDeclaration $declaration, Closure $work): bool
    {
        if ($this->isTaken($declaration->id())) {
            return false;
        }

        try {
            $work();
        } catch (Throwable $throwable) {
            $this->abandon($declaration->id());

            throw $throwable;
        }

        return true;
    }

    /**
     * The work will be delivered again after `$waitSeconds`, so its turn goes on.
     * The worker says it by its events; this is for a host that delivers a lost
     * message again by itself. A message with no turn changes nothing.
     */
    public function goesOn(Envelope $envelope, int $waitSeconds = 0): void
    {
        $this->renew($envelope, max(0, $waitSeconds) + $this->secondsOf($envelope));
    }

    /**
     * The work of `$transport` ended, well or not, and does not run again by
     * itself. The worker says it by its events; this is for a host that gives a
     * lost message up by itself. A message with no turn changes nothing.
     */
    public function ended(Envelope $envelope, string $transport): void
    {
        $stamp = $envelope->last(TurnStamp::class);

        if (!$stamp instanceof TurnStamp) {
            return;
        }

        // Only a queue that the run went to ends it. The worker of the schedule says
        // "handled" too, in symfony/messenger 8 with the stamps of what it sent, and
        // so does who repeats a run from the failure transport.
        $this->change($stamp, static function (array $turn) use ($transport): ?array {
            $left = array_values(array_diff($turn['in'], [$transport]));

            return $left === [] ? null : ['in' => $left] + $turn;
        });
    }

    /**
     * Whether a queued run has the turn. One whose time passed loses it here, and
     * the log says so.
     *
     * @internal
     */
    public function isTaken(string $id): bool
    {
        return $this->guard(function () use ($id): bool {
            $kept = $this->store->get($id);
            $turn = self::read($kept);

            if ($turn !== null && $turn['until'] > $this->now()) {
                return true;
            }

            if ($kept === null) {
                return false;
            }

            // It changed meanwhile: there was news of the work, or it ended.
            if (!$this->store->swap($id, $kept, null)) {
                return self::read($this->store->get($id)) !== null;
            }

            $this->logger?->warning('The turn of the recurring command {id} ended by its time: the run that was sent to a queue gave no news. The next one runs. Look for it in the queue.', ['id' => $id]);

            return false;
        });
    }

    /**
     * Ends the turn of a run whose sending began and did not end: nobody else
     * would give it back. One that was sent keeps it.
     *
     * @internal
     */
    public function abandon(string $id): void
    {
        $number = $this->sending[$id] ?? null;
        unset($this->sending[$id]);

        if ($number !== null) {
            $this->change(new TurnStamp($id, $number), static fn (): ?array => null);
        }
    }

    /**
     * @internal
     */
    public function onSend(SendMessageToTransportsEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $declaration = $envelope->last(DeclarationStamp::class);
        // One that runs at once, here, has the turn of the process.
        $transports = array_keys(array_filter($event->getSenders(), static fn (object $sender): bool => !$sender instanceof SyncTransport));

        if (!$declaration instanceof DeclarationStamp || $transports === []) {
            return;
        }

        $stamp = new TurnStamp($declaration->id, bin2hex(random_bytes(8)));
        $wait = intdiv(max(0, $envelope->last(DelayStamp::class)?->getDelay() ?? 0), 1000);
        $turn = self::write($stamp->number, $this->now() + $wait + $this->secondsOf($envelope), $transports);

        $kept = $this->guard(function () use ($stamp, $turn): bool {
            return $this->store->swap($stamp->id, $this->store->get($stamp->id), $turn);
        });

        if ($kept) {
            $this->sending[$stamp->id] = $stamp->number;
            $event->setEnvelope($envelope->with($stamp));
        }
    }

    /**
     * @internal
     */
    public function onSent(MessageSentToTransportsEvent $event): void
    {
        $stamp = $event->getEnvelope()->last(TurnStamp::class);

        if ($stamp instanceof TurnStamp) {
            unset($this->sending[$stamp->id]);
        }
    }

    /**
     * @internal
     */
    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $this->renew($event->getEnvelope(), max(self::RUNNING_SECONDS, $this->secondsOf($event->getEnvelope())));
    }

    /**
     * @internal
     */
    public function onRetried(WorkerMessageRetriedEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $this->goesOn($envelope, intdiv($envelope->last(DelayStamp::class)?->getDelay() ?? 0, 1000));
    }

    /**
     * @internal
     */
    public function onEnd(WorkerMessageFailedEvent|WorkerMessageHandledEvent $event): void
    {
        if (!$event instanceof WorkerMessageFailedEvent || !$event->willRetry()) {
            $this->ended($event->getEnvelope(), $event->getReceiverName());
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SendMessageToTransportsEvent::class => 'onSend',
            MessageSentToTransportsEvent::class => 'onSent',
            WorkerMessageReceivedEvent::class => 'onReceived',
            WorkerMessageRetriedEvent::class => 'onRetried',
            WorkerMessageHandledEvent::class => 'onEnd',
            // After SendFailedMessageForRetryListener (100), which decides the retry.
            WorkerMessageFailedEvent::class => ['onEnd', 40],
        ];
    }

    private function renew(Envelope $envelope, int $seconds): void
    {
        $stamp = $envelope->last(TurnStamp::class);

        if ($stamp instanceof TurnStamp) {
            $until = $this->now() + $seconds;
            $this->change($stamp, static fn (array $turn): array => ['until' => max($turn['until'], $until)] + $turn);
        }
    }

    /**
     * Changes the turn of this very run, and ends it with null. The turn of
     * another run, or one that ended, stays as it is.
     *
     * @param Closure(array{number: string, until: int, in: list<string>}): (null|array{number: string, until: int, in: list<string>}) $change
     */
    private function change(TurnStamp $stamp, Closure $change): void
    {
        $this->guard(function () use ($stamp, $change): bool {
            // Again when another worker changed it between the two steps.
            for ($attempt = 0; $attempt < 5; ++$attempt) {
                $kept = $this->store->get($stamp->id);
                $turn = self::read($kept);

                if ($turn === null || $turn['number'] !== $stamp->number) {
                    return false;
                }

                $new = $change($turn);

                if ($this->store->swap($stamp->id, $kept, $new === null ? null : self::write($new['number'], $new['until'], $new['in']))) {
                    return true;
                }
            }

            return false;
        });
    }

    private function secondsOf(Envelope $envelope): int
    {
        return min(self::LONGEST_SECONDS, $this->policies->of($envelope->getMessage())->deadlineSeconds);
    }

    /**
     * @param Closure(): bool $step
     */
    private function guard(Closure $step): bool
    {
        try {
            return $step();
        } catch (Throwable $throwable) {
            $this->logger?->error('The turn of a recurring command in a queue was not read or written: {exception_class}. The work goes on without it.', ['exception_class' => $throwable::class, 'exception' => $throwable]);

            return false;
        }
    }

    /**
     * @param list<int|string> $transports
     */
    private static function write(string $number, int $until, array $transports): string
    {
        return json_encode(['number' => $number, 'until' => $until, 'in' => array_map(strval(...), $transports)], JSON_THROW_ON_ERROR);
    }

    /**
     * @return null|array{number: string, until: int, in: list<string>}
     */
    private static function read(?string $kept): ?array
    {
        try {
            $turn = json_decode($kept ?? 'null', true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($turn) || !is_string($turn['number'] ?? null) || !is_int($turn['until'] ?? null) || !is_array($turn['in'] ?? null)) {
            return null;
        }

        return ['number' => $turn['number'], 'until' => $turn['until'], 'in' => array_values(array_filter($turn['in'], is_string(...)))];
    }

    private function now(): int
    {
        return $this->clock?->now()->getTimestamp() ?? time();
    }
}
