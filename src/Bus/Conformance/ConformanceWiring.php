<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Conformance;

use Middag\Framework\Bus\MessageBusFactory;
use Middag\Framework\Bus\Worker\WorkerFactory;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\EventListener\AddErrorDetailsStampListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * What {@see HostReceiverConformanceTestCase} runs a host receiver against: the
 * framework's bus stack, the official retry and failure listeners, an
 * in-memory failure transport and a {@see WorkerFactory}, with no container.
 *
 * @internal
 */
final readonly class ConformanceWiring
{
    public function __construct(
        public WorkerFactory $factory,
        public InMemoryTransport $failureTransport,
        public MultiplierRetryStrategy $retryStrategy,
    ) {}

    /**
     * @param TransportInterface $hostTransport the host transport the retry listener sends to, resolved under `$transportName`
     */
    public static function create(string $transportName, TransportInterface $hostTransport): self
    {
        $dispatcher = new EventDispatcher();
        $logger = new NullLogger();
        $failureTransport = new InMemoryTransport();
        // Far enough away that a retried message is never due again within the tick under test.
        $retryStrategy = new MultiplierRetryStrategy(3, 600_000, 1, 0, 0.0);

        $senders = new ServiceLocator([$transportName => static fn (): TransportInterface => $hostTransport]);

        $dispatcher->addSubscriber(new AddErrorDetailsStampListener());
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(
            $senders,
            new ServiceLocator([$transportName => static fn (): MultiplierRetryStrategy => $retryStrategy]),
            $logger,
        ));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(
            new ServiceLocator([$transportName => static fn (): InMemoryTransport => $failureTransport]),
            $logger,
            [$transportName => 'failed'],
        ));

        $bus = (new MessageBusFactory())->create(
            new HandlersLocator([ConformanceCommand::class => [new HandlerDescriptor(new ConformanceCommandHandler())]]),
            null,
            $dispatcher,
        );

        return new self(new WorkerFactory($dispatcher, $bus, null, null, $logger), $failureTransport, $retryStrategy);
    }
}
