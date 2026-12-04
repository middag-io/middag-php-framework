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

use LogicException;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\DependencyInjection\MessageRoutingPass;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommand;
use Middag\Framework\Tests\Bus\Fixture\OtherMessage;
use Middag\Framework\Tests\Bus\Fixture\PlainRoutedMessage;
use Middag\Framework\Tests\Bus\Fixture\ScheduledTaskOnTransportFixture;
use Middag\Framework\Tests\Bus\Fixture\UnknownTransportMessage;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

/**
 * The routing of a message that cannot work fails the compile, naming the class,
 * where Symfony fails later, on the first dispatch (FW-008, Routing).
 *
 * @internal
 */
#[CoversClass(MessageRoutingPass::class)]
final class MessageRoutingPassTest extends TestCase
{
    #[Test]
    public function aMessageRoutedToAnUnknownTransportFailsTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(UnknownTransportMessage::class . '" is routed to the transport "nowhere", which is not configured');

        BusContainer::build([UnknownTransportMessage::class], $this->options());
    }

    #[Test]
    public function aRoutedMessageThatIsNotACommandFailsWhenTheTransportUsesTheCommandSerializer(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(PlainRoutedMessage::class . '" is routed to the transport "async"');

        BusContainer::build([PlainRoutedMessage::class], $this->options());
    }

    #[Test]
    public function aRouteInTheOptionsIsCheckedToo(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(OtherMessage::class . '" is routed to the transport "async"');
        $this->expectExceptionMessage('does not implement');

        BusContainer::build([], $this->options(routing: [OtherMessage::class => ['async']]));
    }

    #[Test]
    public function aTransportWithAnotherSerializerAcceptsAnyMessage(): void
    {
        $container = BusContainer::build(
            [PlainRoutedMessage::class],
            new MessengerOptions(
                transports: [
                    'async' => new TransportOptions('in-memory://', serializer: 'app.php_serializer'),
                    'failed' => new TransportOptions('in-memory://'),
                ],
                failureTransport: 'failed',
            ),
            static function (ContainerBuilder $container): void {
                $container->register('app.php_serializer', PhpSerializer::class);
            },
        );

        self::assertNotNull($container);
    }

    #[Test]
    public function aNonSynchronousTransportWithoutAFailureTransportFailsTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The transport "async" is not synchronous but has no failure transport');

        BusContainer::build([], new MessengerOptions(transports: ['async' => new TransportOptions('in-memory://')]));
    }

    #[Test]
    public function aTransportOwnFailureTransportIsEnough(): void
    {
        $container = BusContainer::build([], new MessengerOptions(transports: [
            'async' => new TransportOptions('in-memory://', failureTransport: 'failed'),
            'failed' => new TransportOptions('in-memory://', failureTransport: 'failed'),
        ]));

        self::assertNotNull($container);
    }

    #[Test]
    public function aSynchronousTransportNeedsNoFailureTransport(): void
    {
        $container = BusContainer::build([], new MessengerOptions(transports: ['inline' => new TransportOptions('sync://')]));

        self::assertNotNull($container);
    }

    #[Test]
    public function aSchedulerTaskThatNamesACommandSerializerTransportFailsTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(ScheduledTaskOnTransportFixture::class);
        $this->expectExceptionMessage('whose serializer is ' . CommandSerializer::class);

        BusContainer::build([ScheduledTaskOnTransportFixture::class], $this->options());
    }

    #[Test]
    public function aSchedulerTaskMayNameATransportWithAnotherSerializer(): void
    {
        $container = BusContainer::build(
            [ScheduledTaskOnTransportFixture::class],
            new MessengerOptions(
                transports: [
                    'async' => new TransportOptions('in-memory://', serializer: 'app.php_serializer'),
                    'failed' => new TransportOptions('in-memory://'),
                ],
                failureTransport: 'failed',
            ),
            static function (ContainerBuilder $container): void {
                $container->register('app.php_serializer', PhpSerializer::class);
            },
        );

        self::assertNotNull($container);
    }

    #[Test]
    public function aValidRoutingCompiles(): void
    {
        $container = BusContainer::build([AsyncRoutedCommand::class], $this->options());

        self::assertNotNull($container);
    }

    /**
     * @param array<class-string, list<string>> $routing
     */
    private function options(array $routing = []): MessengerOptions
    {
        return new MessengerOptions(
            transports: [
                'async' => new TransportOptions('in-memory://'),
                'failed' => new TransportOptions('in-memory://'),
            ],
            failureTransport: 'failed',
            routing: $routing,
        );
    }
}
