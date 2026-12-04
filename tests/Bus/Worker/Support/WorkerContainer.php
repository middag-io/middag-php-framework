<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Worker\Support;

use ArrayIterator;
use Closure;
use LogicException;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Worker\WorkerFactory;
use Middag\Framework\Bus\Worker\WorkerServices;
use Middag\Framework\Tests\Bus\Fixture\ResettableCounter;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use Middag\Framework\Tests\Bus\Worker\Fixture\WorkerJobHandler;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * A compiled container with `middag.worker_factory`, an "async" in-memory
 * transport, a "failed" one, and a resettable service.
 *
 * @internal
 */
final class WorkerContainer
{
    public static function build(int $maxRetries = 3): ContainerBuilder
    {
        WorkerJobHandler::$attempts = [];

        return BusContainer::build(
            [WorkerJobHandler::class],
            new MessengerOptions(
                transports: [
                    'async' => new TransportOptions('in-memory://', retryStrategy: ['max_retries' => $maxRetries, 'delay' => 0, 'jitter' => 0]),
                    'failed' => new TransportOptions('in-memory://'),
                ],
                failureTransport: 'failed',
            ),
            static function (ContainerBuilder $container): void {
                WorkerServices::register($container);

                // InMemoryTransport is `kernel.reset`: a reset after each message would empty
                // its queue and its records, which is a test-transport trait, not a worker one.
                foreach ($container->getDefinitions() as $id => $definition) {
                    if (str_starts_with($id, 'messenger.transport.')) {
                        $definition->clearTag('kernel.reset');
                    }
                }

                $container->register(ResettableCounter::class, ResettableCounter::class)
                    ->addTag('kernel.reset', ['method' => 'reset'])
                    ->setPublic(true);
                $container->getDefinition('messenger.listener.reset_services')->setPublic(true);
            },
        );
    }

    /**
     * A hard stop for a test that has no other bound: the run fails after
     * `$maxRounds` worker rounds instead of spinning (a MockClock never ends a
     * runaway loop by itself).
     */
    public static function hardStop(EventDispatcherInterface $dispatcher, int $maxRounds = 500): void
    {
        $rounds = 0;
        $dispatcher->addListener(WorkerRunningEvent::class, static function () use (&$rounds, $maxRounds): void {
            if (++$rounds > $maxRounds) {
                throw new LogicException(sprintf('The worker ran more than %d rounds: no stop reached it.', $maxRounds));
            }
        }, 1024);
    }

    public static function factory(ContainerBuilder $container): WorkerFactory
    {
        return $container->get(WorkerServices::FACTORY_ID);
    }

    public static function async(ContainerBuilder $container): InMemoryTransport
    {
        return $container->get('messenger.transport.async');
    }

    public static function failed(ContainerBuilder $container): InMemoryTransport
    {
        return $container->get('messenger.transport.failed');
    }

    /**
     * A receiver that runs `$onGet` on every `get()` and yields nothing.
     */
    public static function callbackReceiver(Closure $onGet): ReceiverInterface
    {
        return new class($onGet) implements ReceiverInterface {
            public int $gets = 0;

            public function __construct(private readonly Closure $onGet) {}

            public function get(): iterable
            {
                ++$this->gets;
                ($this->onGet)($this->gets);

                return new ArrayIterator([]);
            }

            public function ack(Envelope $envelope): void {}

            public function reject(Envelope $envelope): void {}
        };
    }
}
