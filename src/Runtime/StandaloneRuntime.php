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

use Middag\Framework\Bus\Command\CommandWorker;
use Middag\Framework\Bus\Command\WorkerHeartbeatInterface;
use Middag\Framework\Bus\Command\WorkerLimits;
use Middag\Framework\Bus\Contract\MessageBusInterface;
use Middag\Framework\Bus\Contract\TransportInterface;
use Middag\Framework\Bus\MessageBusFactory;
use Middag\Framework\Bus\Retry\AttemptStoreInterface;
use Middag\Framework\Bus\Retry\RetryPolicyInterface;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Bus\Transport\InMemoryTransport;
use Middag\Framework\Bus\Transport\TransportLocator;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\SchemaBuilder;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;

/**
 * The minimum runtime a MIDDAG product needs on a plain PHP host — no Moodle,
 * no WordPress.
 *
 * Three things, which is the whole list a worker actually needs: a database
 * connection, a {@see MessageBusInterface}, and a {@see CommandWorker} that
 * drains it. Everything else a real product wants — repositories, an outbox,
 * lane naming, a strategy resolver — is deliberately NOT here: lane names and
 * a signal outbox are product knowledge that a downstream package layers on top
 * of this class rather than reassembling a second bus.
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
 * transports (e.g. {@see InMemoryTransport} for a test, or
 * {@see DoctrineTransportFactory} for a durable one) to go async: a message is
 * sent to the transports the `routes` map names for it or, when the map does
 * not name it, to the ones its `#[AsMessage]` names, as in Symfony.
 *
 * @api
 */
final class StandaloneRuntime
{
    private ?MessageBusInterface $bus = null;

    private ?PdoConnectionAdapter $connection = null;

    private readonly TransportLocator $transports;

    private readonly bool $hasTransports;

    /**
     * @param PDO                               $pdo        the ONE open connection this process uses
     * @param ContainerInterface                $services   resolves command handlers and signal consumers by class
     *                                                      name; {@see ServiceMap} is enough for a small host
     * @param array<string, TransportInterface> $transports transport name => transport. Empty (the default) means
     *                                                      every message is handled synchronously, `#[AsMessage]`
     *                                                      included.
     * @param array<class-string, list<string>> $routes     command FQCN => the transport names it is sent to.
     *                                                      As in Symfony's SendersLocator, the map wins over the
     *                                                      message's `#[AsMessage]` transport; a command in
     *                                                      neither is handled inline even when transports
     *                                                      exist. With transports and an empty map,
     *                                                      `#[AsMessage]` alone decides.
     * @param iterable<MiddlewareInterface>     $middleware prepended ahead of the send/handle stack
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly ContainerInterface $services = new ServiceMap(),
        array $transports = [],
        private readonly array $routes = [],
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly iterable $middleware = [],
    ) {
        $this->transports = new TransportLocator($transports);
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

    public function transports(): TransportLocator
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
            $this->services,
            $senders,
            null,
            $this->middleware,
        );
    }

    /**
     * A worker draining $transportName (plus $also), through this kernel's bus.
     *
     * @param list<string> $also extra transport names drained in the same pass
     */
    public function worker(
        string $transportName,
        array $also = [],
        ?WorkerLimits $limits = null,
        ?RetryPolicyInterface $retryPolicy = null,
        ?AttemptStoreInterface $attemptStore = null,
        ?WorkerHeartbeatInterface $heartbeat = null,
    ): CommandWorker {
        return new CommandWorker(
            transport: $this->transports->get($transportName),
            bus: $this->bus(),
            transportName: $transportName,
            retryPolicy: $retryPolicy,
            attemptStore: $attemptStore,
            heartbeat: $heartbeat,
            logger: $this->logger,
            limits: $limits,
            transportLocator: $this->transports,
            additionalTransportNames: $also,
        );
    }
}
