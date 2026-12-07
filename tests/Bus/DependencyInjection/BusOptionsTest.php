<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\DependencyInjection;

use Middag\Framework\Bus\DependencyInjection\BusOptions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Tests\Bus\Fixture\OtherMessage;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Fixture\RecordCommandHandler;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\NoHandlerForMessageException;
use Symfony\Component\Messenger\Exception\NoSenderForMessageException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The two `default_middleware` flags of a bus change what a dispatch does:
 * `allowNoHandlers` lets a message without a handler pass, `allowNoSenders:
 * false` refuses a message no transport is routed for (FW-008).
 *
 * @internal
 */
#[CoversClass(BusOptions::class)]
final class BusOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        RecordCommandHandler::reset();
    }

    #[Test]
    public function byDefaultAMessageWithoutAHandlerIsRefused(): void
    {
        $this->expectException(NoHandlerForMessageException::class);
        $this->expectExceptionMessage(OtherMessage::class);

        $this->bus(new BusOptions())->dispatch(new OtherMessage('a'));
    }

    #[Test]
    public function allowNoHandlersLetsAMessageWithoutAHandlerPass(): void
    {
        $envelope = $this->bus(new BusOptions(allowNoHandlers: true))->dispatch(new OtherMessage('a'));

        self::assertEquals(new OtherMessage('a'), $envelope->getMessage(), 'the dispatch returns without an exception');
    }

    #[Test]
    public function byDefaultAnUnroutedMessageIsHandledInline(): void
    {
        $this->bus(new BusOptions())->dispatch(new RecordCommand('a'));

        self::assertSame(['a'], RecordCommandHandler::$handled);
    }

    #[Test]
    public function allowNoSendersFalseRefusesAnUnroutedMessageBeforeItsHandlerRuns(): void
    {
        $bus = $this->bus(new BusOptions(allowNoSenders: false));

        try {
            $bus->dispatch(new RecordCommand('a'));
            self::fail('an unrouted message is refused');
        } catch (NoSenderForMessageException $noSenderForMessageException) {
            self::assertStringContainsString('No sender for message "' . RecordCommand::class . '"', $noSenderForMessageException->getMessage());
        }

        self::assertSame([], RecordCommandHandler::$handled, 'the handler never ran');
    }

    private function bus(BusOptions $options): MessageBusInterface
    {
        $bus = BusContainer::build([RecordCommandHandler::class], new MessengerOptions(buses: ['messenger.bus.default' => $options]))->get('messenger.bus.default');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }
}
