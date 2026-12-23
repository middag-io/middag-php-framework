<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Transport;

use Closure;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\MessageBusFactory;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Fixture\RecordCommandHandler;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\SetupableTransportInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Messenger\Worker;

/**
 * The `doctrine://` DSN over the container's single DBAL connection, against a
 * REAL connection: SQLite in memory, the real `symfony/doctrine-messenger`
 * bridge, the real `messenger_messages` table it creates for itself.
 *
 * @internal
 */
#[CoversClass(DoctrineTransportFactory::class)]
final class DoctrineTransportFactoryTest extends TestCase
{
    private ?DbalConnection $dbal = null;

    protected function setUp(): void
    {
        RecordCommandHandler::reset();

        if (!DoctrineTransportFactory::isAvailable()) {
            self::markTestSkipped((string) DoctrineTransportFactory::missingReason());
        }
    }

    protected function tearDown(): void
    {
        $this->dbal?->close();
        $this->dbal = null;
    }

    #[Test]
    public function itSupportsOnlyTheDoctrineScheme(): void
    {
        $factory = new DoctrineTransportFactory();

        self::assertTrue($factory->supports('doctrine://default', []));
        self::assertTrue($factory->supports('doctrine://default?table_name=queue', []));
        self::assertFalse($factory->supports('in-memory://', []));
        self::assertFalse($factory->supports('redis://localhost', []));
    }

    /**
     * The connection is an input, never something this factory opens. That is
     * what keeps "Doctrine opens a second connection" from being true of the
     * standalone path too.
     */
    #[Test]
    public function itRefusesToGuessAConnection(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage("needs the container's " . DbalConnection::class);

        (new DoctrineTransportFactory())->createTransport('doctrine://default', [], new CommandSerializer());
    }

    #[Test]
    public function theOnlyConnectionNameIsDefault(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('has one connection, named "default"; the DSN names "other"');

        $this->factory()->createTransport('doctrine://other', [], new CommandSerializer());
    }

    #[Test]
    public function itBuildsTheBridgesOwnTransportWithoutWrappingIt(): void
    {
        $transport = $this->transport();

        self::assertSame(DoctrineTransport::class, $transport::class, "a transport is the bridge's, not the framework's");
        self::assertInstanceOf(SetupableTransportInterface::class, $transport);
    }

    /**
     * `auto_setup` is on by default in the bridge: the table has to appear on
     * first use, because a standalone install has no guaranteed migration tool.
     */
    #[Test]
    public function autoSetupCreatesTheQueueTableOnFirstUse(): void
    {
        $dbal = $this->connection();

        self::assertSame([], $this->tables($dbal), 'The fixture database must start empty.');

        $this->transport()->send(new Envelope(new RecordCommand('x')));

        self::assertContains(DoctrineTransportFactory::DEFAULT_TABLE, $this->tables($dbal));
    }

    #[Test]
    public function aCustomTableNameInTheDsnIsHonoured(): void
    {
        $dbal = $this->connection();

        $this->transport('doctrine://default?table_name=component_queue')->send(new Envelope(new RecordCommand('x')));

        $tables = $this->tables($dbal);
        self::assertContains('component_queue', $tables);
        self::assertNotContains(DoctrineTransportFactory::DEFAULT_TABLE, $tables);
    }

    /**
     * Level 1's acceptance criterion, executed: enqueue and consume with
     * `doctrine` over SQLite through a Symfony `Worker`, no downstream package.
     */
    #[Test]
    public function aBusEnqueuesAndDrainsThroughDoctrine(): void
    {
        $dbal = $this->connection();

        // Order matters: DBAL first, then its native PDO. One connection, one
        // database — the queue table and the domain tables in the same session.
        $pdo = $dbal->getNativeConnection();
        self::assertInstanceOf(PDO::class, $pdo);

        $transport = $this->transport();
        $bus = (new MessageBusFactory())->create(
            new HandlersLocator([RecordCommand::class => [new RecordCommandHandler()]]),
            new SendersLocator([RecordCommand::class => ['durable']], new ServiceLocator(['durable' => static fn (): TransportInterface => $transport])),
            new EventDispatcher(),
        );

        $bus->dispatch(new RecordCommand('durable'));

        self::assertSame([], RecordCommandHandler::$handled, 'A routed command must not run at dispatch time.');
        self::assertSame(1, $this->queueDepth($dbal), 'The message must be a row, not a promise.');

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });
        (new Worker(['durable' => $transport], $bus, $dispatcher))->run(['sleep' => 0]);

        self::assertSame(['durable'], RecordCommandHandler::$handled);
        self::assertSame(0, $this->queueDepth($dbal), 'An acked message must leave the pipe.');
    }

    /**
     * The advice of `docs/worker.md`: a message sent inside the transaction
     * that writes the fact goes with it. Rolled back, neither exists.
     */
    #[Test]
    public function aMessageSentInATransactionThatRollsBackIsNotDelivered(): void
    {
        $dbal = $this->connection();
        $transport = $this->transportWithFactTable($dbal);

        try {
            $dbal->transactional($this->writeFactAndSend($dbal, $transport, static fn (): never => throw new RuntimeException('domain failure')));
            self::fail('The failure must reach the caller.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('domain failure', $runtimeException->getMessage());
        }

        self::assertSame(0, (int) $dbal->fetchOne('SELECT COUNT(*) FROM fact'));
        self::assertSame([], [...$transport->get()]);
    }

    /**
     * The control of the test above: the same work, committed, is delivered.
     */
    #[Test]
    public function aMessageSentInATransactionThatCommitsIsDelivered(): void
    {
        $dbal = $this->connection();
        $transport = $this->transportWithFactTable($dbal);

        $dbal->transactional($this->writeFactAndSend($dbal, $transport, static fn (): null => null));

        self::assertSame(1, (int) $dbal->fetchOne('SELECT COUNT(*) FROM fact'));
        self::assertCount(1, [...$transport->get()]);
    }

    /**
     * Acceptance: stamps on {@see CommandSerializer}'s closed list survive the
     * round trip through the table.
     */
    #[Test]
    public function stampsOnTheClosedListSurviveTheRoundTrip(): void
    {
        $transport = $this->transport();

        $transport->send(new Envelope(new RecordCommand('stamped'), [
            new BusNameStamp('middag.bus'),
            new TransportNamesStamp(['heavy']),
            new RedeliveryStamp(4),
        ]));

        $received = null;
        foreach ($transport->get() as $envelope) {
            $received = $envelope;
        }

        self::assertInstanceOf(Envelope::class, $received);

        $message = $received->getMessage();
        self::assertInstanceOf(RecordCommand::class, $message);
        self::assertSame('stamped', $message->value);

        self::assertSame('middag.bus', $received->last(BusNameStamp::class)?->getBusName());
        self::assertSame(['heavy'], $received->last(TransportNamesStamp::class)?->getTransportNames());
        self::assertSame(4, $received->last(RedeliveryStamp::class)?->getRetryCount());

        $transport->ack($received);
    }

    #[Test]
    public function tagsTheFactoryOnlyWhenThePackagesExist(): void
    {
        $container = new ContainerBuilder();
        MessengerDefinitions::register($container);

        $registered = $container->hasDefinition('messenger.transport.doctrine.factory');

        self::assertSame(DoctrineTransportFactory::isAvailable(), $registered);
        self::assertNull(DoctrineTransportFactory::missingReason());
        self::assertTrue($container->getDefinition('messenger.transport.doctrine.factory')->hasTag('messenger.transport_factory'));
    }

    #[Test]
    public function theMissingReasonNamesThePackage(): void
    {
        self::assertSame('symfony/doctrine-messenger', DoctrineTransportFactory::PACKAGE);
        self::assertSame('doctrine/dbal', DoctrineTransportFactory::DBAL_PACKAGE);
    }

    private function transportWithFactTable(DbalConnection $dbal): DoctrineTransport
    {
        $dbal->executeStatement('CREATE TABLE fact (id INTEGER PRIMARY KEY, name TEXT)');

        $transport = $this->transport();
        $transport->setup();

        return $transport;
    }

    /**
     * The fact goes through the framework's adapter over the same PDO, as in
     * the standalone composition.
     */
    private function writeFactAndSend(DbalConnection $dbal, DoctrineTransport $transport, Closure $then): Closure
    {
        $pdo = $dbal->getNativeConnection();
        self::assertInstanceOf(PDO::class, $pdo);

        return static function () use ($pdo, $transport, $then): void {
            (new PdoConnectionAdapter($pdo))->insert('fact', ['name' => 'placed']);
            $transport->send(new Envelope(new RecordCommand('placed')));
            $then();
        };
    }

    private function connection(): DbalConnection
    {
        return $this->dbal ??= DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    private function factory(): DoctrineTransportFactory
    {
        return new DoctrineTransportFactory($this->connection());
    }

    private function transport(string $dsn = 'doctrine://default'): DoctrineTransport
    {
        $transport = $this->factory()->createTransport($dsn, [], new CommandSerializer());

        self::assertInstanceOf(DoctrineTransport::class, $transport);

        return $transport;
    }

    /**
     * @return list<string>
     */
    private function tables(DbalConnection $dbal): array
    {
        return $dbal->createSchemaManager()->listTableNames();
    }

    private function queueDepth(DbalConnection $dbal): int
    {
        return (int) $dbal->fetchOne(
            'SELECT COUNT(*) FROM ' . DoctrineTransportFactory::DEFAULT_TABLE,
        );
    }
}
