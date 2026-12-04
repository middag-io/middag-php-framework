<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime;

use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\MessageBusFactory;
use Middag\Framework\Bus\Worker\WorkerFactory;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\SchemaBuilder;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\EventListener\AddErrorDetailsStampListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The minimum runtime a MIDDAG product needs on a plain PHP host — no Moodle,
 * no WordPress.
 *
 * Two things: a database connection and a Symfony {@see MessageBusInterface}.
 * Everything else a real product wants — repositories, an outbox, lane naming,
 * a strategy resolver — is deliberately NOT here: lane names and an event outbox
 * are product knowledge that a downstream package layers on top of this class
 * rather than reassembling a second bus. The worker that drains a transport is
 * built by {@see WorkerFactory} (FW-008): {@see self::worker()} returns one over
 * this runtime's bus and transports, on the same event dispatcher the bus sends
 * through, with Symfony's retry and failure listeners subscribed.
 *
 * This is also why the framework has, and must keep having, **no `Adapter/`
 * directory**: it is host-agnostic by definition, and that is exactly what
 * makes a host-free kernel belong here.
 *
 * ## Why the caller brings the PDO
 *
 * A kernel that opened its own connection would have to know a DSN, a
 * credential source, and a pooling policy — three host decisions. It takes an
 * open {@see PDO} instead, which also means the transport, the schema builder
 * and the application all provably share ONE connection. With the `doctrine`
 * transport the recommended order is the reverse of the obvious one: build the
 * DBAL connection first, then pass `$dbal->getNativeConnection()` here, so the
 * queue table and the domain tables are in the same database and the same
 * transaction scope.
 *
 * ## Sync is the default
 *
 * With no transports the bus handles every message inline — Symfony's own
 * behaviour, and the only safe default for a host that may have no worker
 * process at all. A queue nobody drains is worse than a slow request. Pass
 * transports (Symfony's `InMemoryTransport` for a test, or one built by
 * `DoctrineTransportFactory` for a durable one) to go async: a message is
 * sent to the transports the `routes` map names for it or, when the map does
 * not name it, to the ones its `#[AsMessage]` names, as in Symfony.
 *
 * @api
 */
final class StandaloneRuntime
{
    private ?MessageBusInterface $bus = null;

    private ?PdoConnectionAdapter $connection = null;

    private ?EventDispatcherInterface $dispatcher = null;

    private ?WorkerFactory $worker = null;

    private readonly ServiceMap $transports;

    private readonly bool $hasTransports;

    /** @var list<string> */
    private readonly array $transportNameList;

    /**
     * @param PDO                                   $pdo              the ONE open connection this process uses
     * @param ContainerInterface                    $services         resolves what the product's code needs by class name; {@see ServiceMap} is enough for a small host
     * @param array<string, TransportInterface>     $transports       transport name => Symfony transport. Empty (the default) means every
     *                                                                message is handled synchronously, `#[AsMessage]` included.
     * @param array<class-string, list<string>>     $routes           message FQCN => the transport names it is sent to.
     *                                                                As in Symfony's SendersLocator, the map wins over the
     *                                                                message's `#[AsMessage]` transport; a message in
     *                                                                neither is handled inline even when transports
     *                                                                exist. With transports and an empty map,
     *                                                                `#[AsMessage]` alone decides.
     * @param array<class-string, list<callable>>   $handlers         message FQCN => its handlers, as Symfony's `HandlersLocator` takes them
     * @param iterable<MiddlewareInterface>         $middleware       added between `failed_message_processing_middleware` and `send_message`
     * @param null|string                           $failureTransport name of the transport (one of `$transports`) that receives a message
     *                                                                whose retries are spent or that must not be retried
     * @param array<string, RetryStrategyInterface> $retryStrategies  transport name => strategy; a transport not named gets FrameworkBundle's
     *                                                                default (3 retries, 1000 ms, multiplier 2, jitter 0.1)
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly ContainerInterface $services = new ServiceMap(),
        array $transports = [],
        private readonly array $routes = [],
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly iterable $middleware = [],
        private readonly array $handlers = [],
        private readonly ?string $failureTransport = null,
        private readonly array $retryStrategies = [],
    ) {
        $this->transports = new ServiceMap($transports);
        $this->transportNameList = array_keys($transports);
        $this->hasTransports = $transports !== [];
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * The framework's connection abstraction over the same PDO — what
     * {@see SchemaBuilder} and repositories take.
     */
    public function connection(): ConnectionAdapterInterface
    {
        return $this->connection ??= new PdoConnectionAdapter($this->pdo);
    }

    public function services(): ContainerInterface
    {
        return $this->services;
    }

    public function logger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * The transports by name, a PSR-11 container of Symfony transports: what a
     * worker takes as its receivers.
     */
    public function transports(): ContainerInterface
    {
        return $this->transports;
    }

    /**
     * The one bus of this process, built on first use and reused after that.
     *
     * Memoised on purpose: a second instance would mean a second senders map,
     * and a message dispatched by a handler would then be routed by different
     * rules than the one that reached the handler.
     */
    public function bus(): MessageBusInterface
    {
        if ($this->bus instanceof MessageBusInterface) {
            return $this->bus;
        }

        // Symfony's SendersLocator reads #[AsMessage] when the routes map does
        // not name the message, so it is built whenever there is somewhere to
        // send to, even with an empty map. With no transports and no routes
        // there is none: every message is handled inline.
        $senders = $this->hasTransports || $this->routes !== []
            ? new SendersLocator($this->routes, $this->transports)
            : null;

        return $this->bus = (new MessageBusFactory())->create(
            new HandlersLocator($this->handlers),
            $senders,
            $this->dispatcher(),
            $this->middleware,
        );
    }

    /**
     * The worker entry point over this runtime's bus and transports, the same
     * {@see WorkerFactory} a container host gets as `middag.worker_factory`.
     *
     * Receivers are the runtime's transports by name: pass them to
     * `WorkerFactory::run()`. Retry and failure transport use Symfony's own
     * listeners over the `$retryStrategies` and `$failureTransport` given to the
     * constructor.
     */
    public function worker(): WorkerFactory
    {
        return $this->worker ??= new WorkerFactory(
            $this->dispatcher(),
            $this->bus(),
            null,
            $this->transports,
            $this->logger,
        );
    }

    /**
     * The one dispatcher of this process: the bus sends through it and the worker
     * dispatches its events on it, as with the shared `event_dispatcher` service.
     */
    private function dispatcher(): EventDispatcherInterface
    {
        if ($this->dispatcher instanceof EventDispatcherInterface) {
            return $this->dispatcher;
        }

        $dispatcher = new EventDispatcher();
        $names = $this->transportNameList;
        $strategies = [];

        foreach ($names as $name) {
            $strategies[$name] = $this->retryStrategies[$name] ?? TransportOptions::defaultRetryStrategy();
        }

        $dispatcher->addSubscriber(new AddErrorDetailsStampListener());
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(
            $this->transports,
            new ServiceMap($strategies),
            $this->logger,
            $dispatcher,
        ));

        if ($this->failureTransport !== null) {
            // Symfony keys the failure senders by the name of the transport the message
            // failed on, and a failure transport does not fail to itself.
            $failureSenders = [];
            $byName = [];

            foreach ($names as $name) {
                if ($name !== $this->failureTransport) {
                    $failureSenders[$name] = fn (): mixed => $this->transports->get($this->failureTransport);
                    $byName[$name] = $this->failureTransport;
                }
            }

            $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(
                new ServiceMap($failureSenders),
                $this->logger,
                $byName,
            ));
        }

        return $this->dispatcher = $dispatcher;
    }
}
