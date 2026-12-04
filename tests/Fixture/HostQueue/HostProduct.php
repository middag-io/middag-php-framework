<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\HostQueue;

use Middag\Framework\Bus\Conformance\ConformanceCommandHandler;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Worker\WorkerFactory;
use Middag\Framework\Bus\Worker\WorkerServices;
use Middag\Framework\Kernel\Container\KernelPasses;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;

/**
 * The product a host task boots, built the way an adapter does it (FW-008, Host
 * contract): the messenger definitions, the host queue registered as
 * `messenger.transport.host` before the configuration so the configurator keeps
 * it, a failure transport, the handler, the worker factory, the shared passes.
 *
 * @internal
 */
final readonly class HostProduct
{
    public const string TRANSPORT = 'host';

    public const string RETRY_STRATEGY = 'messenger.retry.multiplier_retry_strategy.host';

    private function __construct(private ContainerBuilder $container) {}

    public static function boot(): self
    {
        $container = new ContainerBuilder();
        $container->register(ClockInterface::class, NativeClock::class);
        $container->register(LoggerInterface::class, ArrayLogger::class)->setPublic(true);

        MessengerDefinitions::register($container);

        $container->register('messenger.transport.' . self::TRANSPORT, ArrayHostQueue::class)
            ->setArguments([self::TRANSPORT, new Reference(LoggerInterface::class)])
            ->setPublic(true);
        $container->register('messenger.transport.failed', FailableInMemoryTransport::class)->setPublic(true);

        MessengerConfigurator::configure($container, new MessengerOptions(
            transports: [
                self::TRANSPORT => new TransportOptions(
                    'host-queue://',
                    retryStrategy: ['max_retries' => 3, 'delay' => 1000, 'multiplier' => 2, 'max_delay' => 0, 'jitter' => 0.0],
                ),
                'failed' => new TransportOptions('in-memory://'),
            ],
            failureTransport: 'failed',
        ));

        WorkerServices::register($container);

        $container->register(ConformanceCommandHandler::class, ConformanceCommandHandler::class)
            ->setAutoconfigured(true)
            ->setAutowired(true);

        KernelPasses::register($container);

        $container->getDefinition(self::RETRY_STRATEGY)->setPublic(true);
        $container->compile();

        return new self($container);
    }

    public function queue(): ArrayHostQueue
    {
        $queue = $this->container->get('messenger.transport.' . self::TRANSPORT);
        \assert($queue instanceof ArrayHostQueue);

        return $queue;
    }

    public function failureTransport(): FailableInMemoryTransport
    {
        $transport = $this->container->get('messenger.transport.failed');
        \assert($transport instanceof FailableInMemoryTransport);

        return $transport;
    }

    public function retryStrategy(): RetryStrategyInterface
    {
        $strategy = $this->container->get(self::RETRY_STRATEGY);
        \assert($strategy instanceof RetryStrategyInterface);

        return $strategy;
    }

    public function logger(): ArrayLogger
    {
        $logger = $this->container->get(LoggerInterface::class);
        \assert($logger instanceof ArrayLogger);

        return $logger;
    }

    public function workerFactory(): WorkerFactory
    {
        $factory = $this->container->get(WorkerServices::FACTORY_ID);
        \assert($factory instanceof WorkerFactory);

        return $factory;
    }
}
