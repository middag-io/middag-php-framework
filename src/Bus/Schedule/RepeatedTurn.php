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

use Fiber;
use Middag\Framework\Bus\Console\RetryFailedMessagesCommand;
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
    /** @var list<Fiber<mixed, mixed, mixed, mixed>> each one stands inside a turn */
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
        if ($this->toTheQueue && ($declarations = $this->declarationsOf($event->getEnvelope())) !== []) {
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

        foreach ($this->declarationsOf($event->getEnvelope()) as $declaration) {
            // The turn lasts while a closure runs, and the worker calls no closure of ours: this one stops in the middle.
            $inside = new Fiber(fn (): bool => $this->turn->run($declaration, static function (): void {
                Fiber::suspend();
            }));
            $inside->start();

            if (!$inside->isSuspended()) {
                $this->release();

                throw new TurnTakenException(\sprintf('%s is already running, and was not repeated. The message stays in the failures: try when that run ends.', $declaration->commandClass));
            }

            $this->held[] = $inside;
        }
    }

    public function release(): void
    {
        while (($inside = array_pop($this->held)) !== null) {
            $inside->resume();
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Before the person is asked, and after everybody else.
            WorkerMessageReceivedEvent::class => [['onOffer', 20_000], ['onChosen', -20_000]],
            WorkerMessageHandledEvent::class => ['release', -20_000],
            WorkerMessageFailedEvent::class => ['release', -20_000],
        ];
    }

    /**
     * The one that the message says. A failure of a run with no queue does not say it, so
     * it takes the turn of each declaration that gives the same command, or of all of its
     * class when none does.
     *
     * @return list<RecurringCommandDeclaration>
     */
    private function declarationsOf(Envelope $envelope): array
    {
        $message = $envelope->getMessage();
        $ofTheClass = array_values(array_filter($this->catalog->all(), static fn (RecurringCommandDeclaration $declaration): bool => $declaration->commandClass === $message::class));
        $id = $envelope->last(TurnStamp::class)?->id;

        foreach ([
            static fn (RecurringCommandDeclaration $declaration): bool => $declaration->id() === $id,
            static fn (RecurringCommandDeclaration $declaration): bool => $declaration->createCommand() == $message,
        ] as $is) {
            if (($found = array_values(array_filter($ofTheClass, $is))) !== []) {
                return $found;
            }
        }

        return $ofTheClass;
    }
}
