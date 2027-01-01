<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Container;

use Closure;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Middag\Framework\Logging\FailSafeLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * A view of Symfony's dispatcher with one limit: an event dispatched inside 16 others,
 * each one by a listener of the one before, is not delivered. Two events that
 * call each other would otherwise run until the process dies, and lose
 * everything.
 *
 * Nothing is thrown at the limit. Whoever dispatched the event receives it back
 * as if nobody listened, the 16 events around it finish, and one warning for the
 * whole chain names the events. Everything else is Symfony's.
 *
 * @internal
 */
final class LimitedEventDispatcher implements EventDispatcherInterface
{
    public const string SERVICE_ID = 'middag.event_dispatcher.limited';

    /** The most events that run one inside another. */
    public const int MAX_DEPTH = 16;

    /** @var list<string> the events being delivered, the outer one first */
    private array $running = [];

    private bool $warned = false;

    /**
     * @param Closure(): ?LoggerInterface $logger read only when the limit is reached: a logger may need the dispatcher
     */
    public function __construct(
        private readonly EventDispatcherInterface $inner,
        private readonly Closure $logger,
    ) {}

    public function dispatch(object $event, ?string $eventName = null): object
    {
        $name = $eventName ?? $event::class;

        if (\count($this->running) >= self::MAX_DEPTH) {
            $this->warn($name);

            return $event;
        }

        $this->running[] = $name;

        try {
            return $this->inner->dispatch($event, $eventName);
        } finally {
            array_pop($this->running);
            $this->warned = $this->warned && $this->running !== [];
        }
    }

    public function addListener(string $eventName, callable $listener, int $priority = 0): void
    {
        $this->inner->addListener($eventName, $listener, $priority);
    }

    public function addSubscriber(EventSubscriberInterface $subscriber): void
    {
        $this->inner->addSubscriber($subscriber);
    }

    public function removeListener(string $eventName, callable $listener): void
    {
        $this->inner->removeListener($eventName, $listener);
    }

    public function removeSubscriber(EventSubscriberInterface $subscriber): void
    {
        $this->inner->removeSubscriber($subscriber);
    }

    public function getListeners(?string $eventName = null): array
    {
        return $this->inner->getListeners($eventName);
    }

    public function getListenerPriority(string $eventName, callable $listener): ?int
    {
        return $this->inner->getListenerPriority($eventName, $listener);
    }

    public function hasListeners(?string $eventName = null): bool
    {
        return $this->inner->hasListeners($eventName);
    }

    private function warn(string $name): void
    {
        if ($this->warned) {
            return;
        }

        // Before the logger: one that dispatches an event would come back here.
        $this->warned = true;
        $logger = ($this->logger)();

        (new FailSafeLogger($logger ?? new ErrorLogFallbackLogger()))->warning(
            '[event] "{event}" was not delivered: it was dispatched inside {limit} other events. Look for two that call each other: {chain}',
            ['event' => $name, 'limit' => self::MAX_DEPTH, 'chain' => implode(' > ', $this->running)],
        );
    }
}
