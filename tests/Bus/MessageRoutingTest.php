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

use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommand;
use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommandHandler;
use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Middag\Framework\Tests\Bus\Fixture\Handlers\InvokeHandler;
use Middag\Framework\Tests\Bus\Fixture\MultiRoutedCommand;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Routing is `#[AsMessage(transport:)]` on the message class, read by
 * `SendersLocator`; a class that cannot carry the attribute is routed through
 * `MessengerOptions::$routing`; no attribute and no route means sync. The caller
 * never decides: there is one dispatch call (FW-008, Routing).
 *
 * @internal
 */
#[CoversNothing]
final class MessageRoutingTest extends TestCase
{
    protected function setUp(): void
    {
        HandlerLog::reset();
        AsyncRoutedCommandHandler::reset();
    }

    #[Test]
    public function aMessageIsRoutedByItsAsMessageAttribute(): void
    {
        $container = $this->container();

        $container->get('messenger.bus.default')->dispatch(new AsyncRoutedCommand('queued'));

        self::assertSame([], AsyncRoutedCommandHandler::$handled, 'the handler did not run at dispatch');
        self::assertCount(1, $this->transport($container, 'async')->getSent());
        self::assertCount(0, $this->transport($container, 'low')->getSent());
    }

    #[Test]
    public function aRepeatedAttributeRoutesToEveryNamedTransport(): void
    {
        $container = $this->container();

        $container->get('messenger.bus.default')->dispatch(new MultiRoutedCommand('both'));

        self::assertCount(1, $this->transport($container, 'async')->getSent());
        self::assertCount(1, $this->transport($container, 'low')->getSent());
    }

    #[Test]
    public function aClassThatCannotCarryTheAttributeIsRoutedByTheOptions(): void
    {
        $container = $this->container(routing: [RecordCommand::class => ['low']]);

        $container->get('messenger.bus.default')->dispatch(new RecordCommand('vendor'));

        self::assertSame([], HandlerLog::$calls);
        self::assertCount(1, $this->transport($container, 'low')->getSent());
        self::assertCount(0, $this->transport($container, 'async')->getSent());
    }

    #[Test]
    public function theOptionsWinOverTheAttribute(): void
    {
        $container = $this->container(routing: [AsyncRoutedCommand::class => ['low']]);

        $container->get('messenger.bus.default')->dispatch(new AsyncRoutedCommand('mapped'));

        self::assertCount(0, $this->transport($container, 'async')->getSent());
        self::assertCount(1, $this->transport($container, 'low')->getSent());
    }

    #[Test]
    public function aMessageWithNeitherAttributeNorRouteIsHandledInline(): void
    {
        $container = $this->container();

        $container->get('messenger.bus.default')->dispatch(new RecordCommand('inline'));

        self::assertSame(['invoke:inline'], HandlerLog::$calls);
        self::assertCount(0, $this->transport($container, 'async')->getSent());
        self::assertCount(0, $this->transport($container, 'low')->getSent());
    }

    #[Test]
    public function withNoTransportsEveryMessageIsHandledInline(): void
    {
        $container = BusContainer::build([InvokeHandler::class]);

        $container->get('messenger.bus.default')->dispatch(new RecordCommand('inline'));

        self::assertSame(['invoke:inline'], HandlerLog::$calls);
    }

    /**
     * @param array<class-string, list<string>> $routing
     */
    private function container(array $routing = []): ContainerBuilder
    {
        return BusContainer::build(
            [InvokeHandler::class, AsyncRoutedCommandHandler::class, AsyncRoutedCommand::class, MultiRoutedCommand::class],
            new MessengerOptions(
                transports: [
                    'async' => new TransportOptions('in-memory://'),
                    'low' => new TransportOptions('in-memory://'),
                    'failed' => new TransportOptions('in-memory://'),
                ],
                failureTransport: 'failed',
                routing: $routing,
            ),
        );
    }

    private function transport(ContainerBuilder $container, string $name): InMemoryTransport
    {
        $transport = $container->get('messenger.transport.' . $name);
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
