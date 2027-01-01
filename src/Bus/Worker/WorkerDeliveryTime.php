<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Worker;

use InvalidArgumentException;
use Middag\Framework\Bus\Contract\DeliveryTimeInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\Exception\RuntimeException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Worker;
use WeakMap;

/**
 * Asks for more time through the keepalive of Symfony's {@see Worker}, the one
 * that `messenger:consume --keepalive` uses. The worker knows the message in
 * hand and its receiver, so a transport that implements
 * {@see KeepaliveReceiverInterface} needs nothing else, and one that does not
 * has no limit to move.
 *
 * It keeps the workers that are running: with one inside another, both messages
 * wait for the same handler, and both get the time.
 *
 * @internal
 */
final class WorkerDeliveryTime implements DeliveryTimeInterface, EventSubscriberInterface
{
    /** @var WeakMap<Worker, true> a run that ends with an exception sends no event, and leaves with its worker */
    private WeakMap $running;

    /** @var array<string, Envelope> the message in hand, by the name of its receiver */
    private array $inHand = [];

    /**
     * @param null|ContainerInterface $receivers `messenger.receiver_locator`: a retry by the command gives the worker a receiver
     *                                           of one message, with no keepalive, in the place of the one that keeps the message
     */
    public function __construct(
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ContainerInterface $receivers = null,
    ) {
        $this->running = new WeakMap();
    }

    public function extend(int $seconds): void
    {
        if ($seconds < 1) {
            throw new InvalidArgumentException(sprintf('A delivery is extended by at least 1 second, %d given.', $seconds));
        }

        foreach ($this->running as $worker => $running) {
            try {
                if (!$this->askTheFailureTransport($worker, $seconds)) {
                    $worker->keepalive($seconds);
                }
            } catch (TransportException $transportException) {
                $this->logger?->warning('The delivery of the message in hand was not extended.', ['exception' => $transportException::class]);
            } catch (RuntimeException) {
                // The receiver has no keepalive: nothing takes the message back.
            }
        }
    }

    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $this->inHand[$event->getReceiverName()] = $event->getEnvelope();
    }

    public function onEnded(WorkerMessageFailedEvent|WorkerMessageHandledEvent $event): void
    {
        unset($this->inHand[$event->getReceiverName()]);
    }

    public function onStarted(WorkerStartedEvent $event): void
    {
        $this->running[$event->getWorker()] = true;
    }

    public function onStopped(WorkerStoppedEvent $event): void
    {
        unset($this->running[$event->getWorker()]);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerStartedEvent::class => 'onStarted',
            WorkerStoppedEvent::class => 'onStopped',
            WorkerMessageReceivedEvent::class => 'onReceived',
            WorkerMessageHandledEvent::class => 'onEnded',
            WorkerMessageFailedEvent::class => 'onEnded',
        ];
    }

    /**
     * A message of a failure transport is kept by that transport, also when the
     * worker of a retry has only a receiver of one message.
     */
    private function askTheFailureTransport(Worker $worker, int $seconds): bool
    {
        $asked = false;

        foreach ($worker->getMetadata()->getTransportNames() as $name) {
            $envelope = $this->inHand[$name] ?? null;

            if (!$envelope?->last(SentToFailureTransportStamp::class) instanceof SentToFailureTransportStamp || $this->receivers?->has($name) !== true) {
                continue;
            }

            $receiver = $this->receivers->get($name);

            if ($receiver instanceof KeepaliveReceiverInterface) {
                $receiver->keepalive($envelope, $seconds);
                $asked = true;
            }
        }

        return $asked;
    }
}
