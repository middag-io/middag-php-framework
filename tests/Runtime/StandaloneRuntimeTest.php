<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Runtime\ServiceMap;
use Middag\Framework\Runtime\StandaloneRuntime;
use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommand;
use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommandHandler;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Fixture\RecordCommandHandler;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

/**
 * The host-free runtime.
 *
 * A real PDO (SQLite in memory), a real bus and a real Symfony `Worker` — nothing
 * here is a double, because the claim under test is "a MIDDAG product boots and
 * drains work on a plain PHP host", and a mock cannot be evidence of that.
 *
 * @internal
 */
#[CoversClass(StandaloneRuntime::class)]
final class StandaloneRuntimeTest extends TestCase
{
    protected function setUp(): void
    {
        RecordCommandHandler::reset();
        AsyncRoutedCommandHandler::reset();
    }

    /**
     * Decision G1h: with no transports every message runs inline. A queue
     * nobody drains is worse than a slow request, so this is the only safe
     * default for a host that may have no worker process at all.
     */
    #[Test]
    public function withNoTransportsEveryMessageIsHandledInline(): void
    {
        $kernel = $this->kernel();

        $kernel->bus()->dispatch(new RecordCommand('inline'));

        self::assertSame(['inline'], RecordCommandHandler::$handled);
    }

    #[Test]
    public function aRoutedCommandWaitsForTheWorker(): void
    {
        $transport = new InMemoryTransport();
        $kernel = $this->kernel(
            transports: ['async' => $transport],
            routes: [RecordCommand::class => ['async']],
        );

        $kernel->bus()->dispatch(new RecordCommand('queued'));

        self::assertSame([], RecordCommandHandler::$handled, 'A routed command must not run at dispatch time.');

        $this->drain($kernel, ['async']);

        self::assertSame(['queued'], RecordCommandHandler::$handled);
        self::assertSame([], $transport->get(), 'The worker must ack what it handled.');
    }

    /**
     * A command absent from the routes runs inline even while transports exist —
     * routing is per message, not per kernel.
     */
    #[Test]
    public function anUnroutedCommandStillRunsInlineWhenTransportsExist(): void
    {
        $kernel = $this->kernel(
            transports: ['async' => new InMemoryTransport()],
            routes: ['Some\Other\Command' => ['async']],
        );

        $kernel->bus()->dispatch(new RecordCommand('still-inline'));

        self::assertSame(['still-inline'], RecordCommandHandler::$handled);
    }

    #[Test]
    public function anAsMessageCommandIsSentToItsTransportWithAnEmptyRoutesMap(): void
    {
        $transport = new InMemoryTransport();
        $kernel = $this->kernel(transports: ['async' => $transport]);

        $kernel->bus()->dispatch(new AsyncRoutedCommand('queued'));

        self::assertSame([], AsyncRoutedCommandHandler::$handled, '#[AsMessage] routes the command, as in Symfony.');
        self::assertCount(1, $transport->get());

        $this->drain($kernel, ['async']);

        self::assertSame(['queued'], AsyncRoutedCommandHandler::$handled);
    }

    #[Test]
    public function theRoutesMapWinsOverAsMessage(): void
    {
        $async = new InMemoryTransport();
        $low = new InMemoryTransport();
        $kernel = $this->kernel(
            transports: ['async' => $async, 'low' => $low],
            routes: [AsyncRoutedCommand::class => ['low']],
        );

        $kernel->bus()->dispatch(new AsyncRoutedCommand('mapped'));

        self::assertSame([], $async->get());
        self::assertCount(1, $low->get());
    }

    #[Test]
    public function withNoTransportsAnAsMessageCommandIsHandledInline(): void
    {
        $kernel = $this->kernel();

        $kernel->bus()->dispatch(new AsyncRoutedCommand('inline'));

        self::assertSame(['inline'], AsyncRoutedCommandHandler::$handled);
    }

    #[Test]
    public function aCommandWithoutAsMessageRunsInlineWithTransportsAndAnEmptyRoutesMap(): void
    {
        $transport = new InMemoryTransport();
        $kernel = $this->kernel(transports: ['async' => $transport]);

        $kernel->bus()->dispatch(new RecordCommand('inline'));

        self::assertSame(['inline'], RecordCommandHandler::$handled);
        self::assertSame([], $transport->get());
    }

    /**
     * One bus per process. A second instance would carry a second senders map,
     * and a command dispatched from inside a handler would then be routed by
     * different rules than the one that reached it.
     */
    #[Test]
    public function theBusIsBuiltOnceAndReused(): void
    {
        $kernel = $this->kernel();

        self::assertSame($kernel->bus(), $kernel->bus());
    }

    #[Test]
    public function theConnectionIsTheOnePdoThatWasHandedIn(): void
    {
        $pdo = $this->pdo();
        $kernel = new StandaloneRuntime($pdo);

        self::assertSame($pdo, $kernel->pdo());
        self::assertInstanceOf(ConnectionAdapterInterface::class, $kernel->connection());
        self::assertSame($kernel->connection(), $kernel->connection(), 'The adapter must be memoised, not rebuilt.');

        // Proof it is really the same session: a temp table created through the
        // adapter is visible on the PDO the caller still holds.
        $kernel->connection()->execute('CREATE TABLE probe (id INTEGER PRIMARY KEY)');

        self::assertNotFalse($pdo->query('SELECT COUNT(*) FROM probe'));
    }

    #[Test]
    public function theTransportsAreExposedByNameForAWorker(): void
    {
        $async = new InMemoryTransport();
        $kernel = $this->kernel(transports: ['async' => $async]);

        self::assertSame($async, $kernel->transports()->get('async'));
        self::assertFalse($kernel->transports()->has('low'));
    }

    #[Test]
    public function aWorkerDrainsEveryNamedTransportInOnePass(): void
    {
        $kernel = $this->kernel(
            transports: ['async' => new InMemoryTransport(), 'low' => new InMemoryTransport()],
            routes: [RecordCommand::class => ['async', 'low']],
        );

        $kernel->bus()->dispatch(new RecordCommand('both'));

        $this->drain($kernel, ['async', 'low']);

        self::assertSame(['both', 'both'], RecordCommandHandler::$handled, 'A command routed to two transports is one message on each.');
    }

    /**
     * Runs a Symfony `Worker` over the named transports until a round finds
     * nothing; the stop-when-idle listener is this test's own.
     *
     * @param list<string> $names
     */
    private function drain(StandaloneRuntime $kernel, array $names): void
    {
        $receivers = [];

        foreach ($names as $name) {
            $receivers[$name] = $kernel->transports()->get($name);
        }

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        (new Worker($receivers, $kernel->bus(), $dispatcher))->run(['sleep' => 0]);
    }

    /**
     * @param array<string, InMemoryTransport>  $transports
     * @param array<class-string, list<string>> $routes
     */
    private function kernel(array $transports = [], array $routes = []): StandaloneRuntime
    {
        return new StandaloneRuntime(
            pdo: $this->pdo(),
            services: new ServiceMap(),
            transports: $transports,
            routes: $routes,
            handlers: [
                RecordCommand::class => [new RecordCommandHandler()],
                AsyncRoutedCommand::class => [new AsyncRoutedCommandHandler()],
            ],
        );
    }

    private function pdo(): PDO
    {
        return new PDO('sqlite::memory:');
    }
}
