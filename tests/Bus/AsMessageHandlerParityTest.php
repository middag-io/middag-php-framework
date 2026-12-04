<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use LogicException;
use Middag\Framework\Bus\DependencyInjection\BusOptions;
use Middag\Framework\Bus\DependencyInjection\MessengerAutoconfiguration;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommand;
use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommandHandler;
use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Middag\Framework\Tests\Bus\Fixture\Handlers\BuiltinTypeHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\DefaultPriorityHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\FromTransportHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\HandlesHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\HighPriorityHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\InterfaceHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\InvokeHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\LowPriorityHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\MethodConflictHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\MethodLevelHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\MissingMethodHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\NoArgumentHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\SecondaryBusHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\UnionHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\UnknownBusHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\WildcardHandler;
use Middag\Framework\Tests\Bus\Fixture\OtherMessage;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * `#[AsMessageHandler]` is the only handler attribute, and `handles`, `method`,
 * `priority`, `fromTransport` and `bus` are all honoured: the cases of
 * Symfony's `HandlersLocatorTest` and `MessengerPassTest`, run through the
 * framework's autoconfiguration and `KernelPasses::register()` (FW-008,
 * Handlers). Sync dispatch, and async dispatch over Symfony's
 * `InMemoryTransport` and the Doctrine transport.
 *
 * @internal
 */
#[CoversClass(MessengerAutoconfiguration::class)]
final class AsMessageHandlerParityTest extends TestCase
{
    protected function setUp(): void
    {
        HandlerLog::reset();
        AsyncRoutedCommandHandler::reset();
    }

    #[Test]
    public function theMessageClassComesFromTheFirstArgumentOfInvoke(): void
    {
        $bus = $this->bus([InvokeHandler::class]);

        $bus->dispatch(new RecordCommand('a'));

        self::assertSame(['invoke:a'], HandlerLog::$calls);
    }

    #[Test]
    public function handlesAndMethodOnTheAttributeWinOverTheArgumentType(): void
    {
        $this->bus([HandlesHandler::class])->dispatch(new RecordCommand('a'));

        self::assertSame(['handles:' . RecordCommand::class], HandlerLog::$calls);
    }

    #[Test]
    public function aMethodLevelAttributeRegistersThatMethodForItsArgumentType(): void
    {
        $bus = $this->bus([MethodLevelHandler::class]);

        $bus->dispatch(new RecordCommand('a'));
        $bus->dispatch(new OtherMessage('b'));

        self::assertSame(['method:record:a', 'method:other:b'], HandlerLog::$calls);
    }

    #[Test]
    public function aMethodLevelAttributeThatAlsoSetsMethodIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('AsMessageHandler attribute cannot declare a method on');

        $this->bus([MethodConflictHandler::class]);
    }

    #[Test]
    public function aHigherPriorityRunsFirst(): void
    {
        $this->bus([LowPriorityHandler::class, DefaultPriorityHandler::class, HighPriorityHandler::class])
            ->dispatch(new RecordCommand('a'));

        self::assertSame(['HighPriorityHandler', 'DefaultPriorityHandler', 'LowPriorityHandler'], HandlerLog::$calls);
    }

    #[Test]
    public function aUnionTypeHandlesEveryClassOfTheUnion(): void
    {
        $bus = $this->bus([UnionHandler::class]);

        $bus->dispatch(new RecordCommand('a'));
        $bus->dispatch(new OtherMessage('b'));

        self::assertSame(['union:' . RecordCommand::class, 'union:' . OtherMessage::class], HandlerLog::$calls);
    }

    #[Test]
    public function aWildcardAndAnInterfaceHandlerReceiveEveryMatchingMessage(): void
    {
        $bus = $this->bus([WildcardHandler::class, InterfaceHandler::class]);

        $bus->dispatch(new OtherMessage('b'));
        $bus->dispatch(new RecordCommand('a'));

        self::assertEqualsCanonicalizing(
            [
                'wildcard:' . OtherMessage::class,
                'interface:' . RecordCommand::class,
                'wildcard:' . RecordCommand::class,
            ],
            HandlerLog::$calls,
            'the wildcard handles both messages and the interface handler only the command',
        );
    }

    #[Test]
    public function aHandlerNamedByBusIsRegisteredOnThatBusOnly(): void
    {
        $container = BusContainer::build(
            [SecondaryBusHandler::class, InvokeHandler::class],
            new MessengerOptions(
                buses: ['messenger.bus.default' => new BusOptions(), 'messenger.bus.secondary' => new BusOptions(allowNoHandlers: true)],
                defaultBus: 'messenger.bus.default',
            ),
            static function (ContainerBuilder $container): void {
                $container->getDefinition('messenger.bus.secondary')->setPublic(true);
            },
        );

        $container->get('messenger.bus.default')->dispatch(new RecordCommand('a'));
        $container->get('messenger.bus.secondary')->dispatch(new RecordCommand('b'));

        self::assertEqualsCanonicalizing(['invoke:a', 'invoke:b', 'secondary:b'], HandlerLog::$calls);
        self::assertSame(1, count(array_keys(HandlerLog::$calls, 'secondary:b', true)));
        self::assertNotContains('secondary:a', HandlerLog::$calls, 'the default bus never ran the secondary handler');
    }

    #[Test]
    public function aBusThatDoesNotExistIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('bus "messenger.bus.missing" specified on the tag "messenger.message_handler" does not exist');

        $this->bus([UnknownBusHandler::class]);
    }

    #[Test]
    public function aMethodThatDoesNotExistIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('method "' . MissingMethodHandler::class . '::nope()" does not exist');

        $this->bus([MissingMethodHandler::class]);
    }

    #[Test]
    public function anArgumentWithoutAClassTypeIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must be a class');

        $this->bus([BuiltinTypeHandler::class]);
    }

    #[Test]
    public function aHandlerWithoutArgumentsIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('requires at least one argument');

        $this->bus([NoArgumentHandler::class]);
    }

    #[Test]
    public function fromTransportRunsOnlyForAMessageReceivedFromThatTransport(): void
    {
        $container = BusContainer::build(
            [FromTransportHandler::class, AsyncRoutedCommandHandler::class],
            $this->twoTransports(routing: [AsyncRoutedCommand::class => ['async', 'low']]),
        );

        $container->get('messenger.bus.default')->dispatch(new AsyncRoutedCommand('a'));

        self::assertSame([], HandlerLog::$calls, 'the message was queued, nothing ran at dispatch');

        BusContainer::drain($container, ['async' => $container->get('messenger.transport.async')]);

        self::assertSame(['a'], AsyncRoutedCommandHandler::$handled, 'the plain handler ran for the copy from async');
        self::assertSame([], HandlerLog::$calls, 'the from_transport handler skipped a message received from another transport');

        BusContainer::drain($container, ['low' => $container->get('messenger.transport.low')]);

        self::assertSame(['from-transport:a'], HandlerLog::$calls, 'received from low, so the from_transport handler ran');
        self::assertSame(['a', 'a'], AsyncRoutedCommandHandler::$handled);
    }

    #[Test]
    public function aSyncDispatchHandlesInlineAndAnAsyncOneWaitsForTheWorker(): void
    {
        $container = BusContainer::build([InvokeHandler::class, AsyncRoutedCommandHandler::class], $this->twoTransports());
        $bus = $container->get('messenger.bus.default');

        $bus->dispatch(new RecordCommand('inline'));
        $bus->dispatch(new AsyncRoutedCommand('queued'));

        self::assertSame(['invoke:inline'], HandlerLog::$calls);
        self::assertSame([], AsyncRoutedCommandHandler::$handled);

        $async = $container->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        self::assertCount(1, $async->getSent());

        BusContainer::drain($container, ['async' => $async]);

        self::assertSame(['queued'], AsyncRoutedCommandHandler::$handled);
        self::assertSame([], $async->get(), 'the worker acked what it handled');
    }

    #[Test]
    public function aMessageIsHandledThroughTheDoctrineTransport(): void
    {
        if (!DoctrineTransportFactory::isAvailable()) {
            self::markTestSkipped((string) DoctrineTransportFactory::missingReason());
        }

        $container = BusContainer::build(
            [InvokeHandler::class],
            new MessengerOptions(
                transports: [
                    'durable' => new TransportOptions('doctrine://default?table_name=queue'),
                    'failed' => new TransportOptions('in-memory://'),
                ],
                failureTransport: 'failed',
                routing: [RecordCommand::class => ['durable']],
            ),
            static function (ContainerBuilder $container): void {
                $container->register(DbalConnection::class, DbalConnection::class)
                    ->setFactory([DriverManager::class, 'getConnection'])
                    ->setArguments([['driver' => 'pdo_sqlite', 'memory' => true]])
                    ->setPublic(true);
            },
        );

        $container->get('messenger.bus.default')->dispatch(new RecordCommand('durable'));

        self::assertSame([], HandlerLog::$calls, 'a routed message does not run at dispatch');

        BusContainer::drain($container, ['durable' => $container->get('messenger.transport.durable')]);

        self::assertSame(['invoke:durable'], HandlerLog::$calls);
    }

    /**
     * @param list<class-string> $handlers
     */
    private function bus(array $handlers): MessageBusInterface
    {
        return BusContainer::build($handlers)->get('messenger.bus.default');
    }

    /**
     * @param array<class-string, list<string>> $routing
     */
    private function twoTransports(array $routing = []): MessengerOptions
    {
        return new MessengerOptions(
            transports: [
                'async' => new TransportOptions('in-memory://'),
                'low' => new TransportOptions('in-memory://'),
                'failed' => new TransportOptions('in-memory://'),
            ],
            failureTransport: 'failed',
            routing: $routing,
        );
    }
}
