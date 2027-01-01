<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Schedule;

use Fiber;
use Middag\Framework\Bus\Console\RetryFailedMessagesCommand;
use Middag\Framework\Bus\Contract\CommandInterface;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;

/**
 * The turn of a recurring command that a person repeats from the failures
 * ({@see RetryFailedMessagesCommand}): from the moment the person chose to repeat it
 * until the work ends.
 *
 * A message whose turn is taken is not touched, so it stays in the failures as it was.
 *
 * @internal
 */
final class RepeatedTurn implements EventSubscriberInterface
{
    /** @var list<array{Fiber<mixed, mixed, mixed, mixed>, bool}> each one stands inside a turn, and says whether the message is of that schedule */
    private array $held = [];

    public function __construct(
        private readonly RecurringCommandCatalog $catalog,
        private readonly RecurringTurnInterface $turn,
        private readonly bool $toTheQueue = false,
    ) {}

    /**
     * Whoever sends the message to its queue again has no turn to give it.
     *
     * @throws TurnTakenException
     */
    public function onOffer(WorkerMessageReceivedEvent $event): void
    {
        if ($this->toTheQueue && ($declarations = $this->schedulesOf($event->getEnvelope())[0]) !== []) {
            throw new TurnTakenException(\sprintf('%s is a recurring command: sent to its queue it would run beside the one of its schedule. Repeat it here, without --redispatch.', $declarations[0]->commandClass));
        }
    }

    /**
     * @throws TurnTakenException
     */
    public function onChosen(WorkerMessageReceivedEvent $event): void
    {
        if (!$event->shouldHandle()) {
            return;
        }

        [$declarations, $isKnown] = $this->schedulesOf($event->getEnvelope());

        foreach ($declarations as $declaration) {
            // The turn lasts while a closure runs, and the worker calls no closure of ours: this one stops in the middle.
            $inside = new Fiber(fn (): bool => $this->turn->run($declaration, static function (): void {
                Fiber::suspend();
            }));
            $inside->start();

            if (!$inside->isSuspended()) {
                $this->release();

                throw new TurnTakenException(\sprintf('%s is already running, and was not repeated. The message stays in the failures: try when that run ends.', $declaration->commandClass));
            }

            $this->held[] = [$inside, $isKnown];
        }
    }

    public function onHandled(): void
    {
        $this->release(true);
    }

    /**
     * A time that passed meanwhile counts as run only for the schedule whose command ran,
     * and ran well. The others still run what is due.
     */
    public function release(bool $ran = false): void
    {
        while (($held = array_pop($this->held)) !== null) {
            [$inside, $isKnown] = $held;

            if ($ran && $isKnown) {
                $inside->resume();

                continue;
            }

            try {
                $inside->throw(new TurnWithoutRun());
            } catch (TurnWithoutRun) {
            }
        }
    }

    public function onFailed(): void
    {
        $this->release();
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Before the person is asked, and after everybody else.
            WorkerMessageReceivedEvent::class => [['onOffer', 20_000], ['onChosen', -20_000]],
            WorkerMessageHandledEvent::class => ['onHandled', -20_000],
            WorkerMessageFailedEvent::class => ['onFailed', -20_000],
        ];
    }

    /**
     * The one that the message says. A failure of a run with no queue does not say it, so
     * it takes the turn of each declaration that gives the same command, or of all of its
     * class when none does.
     *
     * @return array{list<RecurringCommandDeclaration>, bool} and whether the message is of them
     */
    private function schedulesOf(Envelope $envelope): array
    {
        $message = $envelope->getMessage();
        $content = self::contentOf($message);
        $ofTheClass = array_values(array_filter($this->catalog->all(), static fn (RecurringCommandDeclaration $declaration): bool => $declaration->commandClass === $message::class));
        $id = $envelope->last(TurnStamp::class)?->id;

        foreach ([
            static fn (RecurringCommandDeclaration $declaration): bool => $declaration->id() === $id,
            static fn (RecurringCommandDeclaration $declaration): bool => $content !== null && self::contentOf($declaration->createCommand()) === $content,
        ] as $is) {
            if (($found = array_values(array_filter($ofTheClass, $is))) !== []) {
                return [$found, true];
            }
        }

        return [$ofTheClass, false];
    }

    /** What a queue keeps of the command, where '10' and '1e1' are not the same. */
    private static function contentOf(object $command): ?string
    {
        return $command instanceof CommandInterface ? json_encode($command->toPayload(), JSON_THROW_ON_ERROR) : null;
    }
}
