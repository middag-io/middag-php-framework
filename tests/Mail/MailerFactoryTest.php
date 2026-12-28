<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Mail;

use Middag\Framework\Mail\MailerFactory;
use Middag\Framework\Mail\Transport\RecipientReportingTransport;
use Middag\Framework\Tests\Mail\Support\RecordingHostTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Email;

/**
 * The mailer factory honours the DSN or the host transport it is given, and
 * with a bus it dispatches the mail instead of sending it inline (FW-023).
 *
 * @internal
 */
#[CoversClass(MailerFactory::class)]
final class MailerFactoryTest extends TestCase
{
    #[Test]
    public function overSendsThroughTheGivenHostTransport(): void
    {
        $transport = new RecordingHostTransport();

        MailerFactory::over($transport)->send($this->email());

        self::assertCount(1, $transport->delivered);
        self::assertSame('Weekly report', $transport->delivered[0]->getSubject());
    }

    #[Test]
    public function aGivenDsnPicksItsTransport(): void
    {
        $transport = MailerFactory::transport('smtp://127.0.0.1:1');

        self::assertInstanceOf(RecipientReportingTransport::class, $transport);
        self::assertSame('smtp://127.0.0.1:1', (string) $transport);
    }

    #[Test]
    public function createSendsThroughTheTransportOfItsDsn(): void
    {
        // Port 1 refuses the connection: the failure proves the mail went to the DSN, not to null://.
        try {
            MailerFactory::create('smtp://127.0.0.1:1')->send($this->email());
            self::fail('the SMTP transport of the DSN was used');
        } catch (TransportExceptionInterface $transportException) {
            self::assertStringContainsString('127.0.0.1:1', $transportException->getMessage());
        }
    }

    #[Test]
    public function withABusCreateDispatchesTheMailInsteadOfSendingIt(): void
    {
        $bus = $this->recordingBus();

        // The DSN would fail if the mail were sent inline.
        MailerFactory::create('smtp://127.0.0.1:1', bus: $bus)->send($this->email());

        self::assertCount(1, $bus->dispatched);
        $message = $bus->dispatched[0];
        self::assertInstanceOf(SendEmailMessage::class, $message);
        self::assertInstanceOf(Email::class, $message->getMessage());
        self::assertSame('Weekly report', $message->getMessage()->getSubject());
    }

    #[Test]
    public function withABusOverDispatchesTheMailAndTheHostTransportDeliversNothing(): void
    {
        $bus = $this->recordingBus();
        $transport = new RecordingHostTransport();

        MailerFactory::over($transport, bus: $bus)->send($this->email());

        self::assertSame([], $transport->delivered);
        self::assertCount(1, $bus->dispatched);
        self::assertInstanceOf(SendEmailMessage::class, $bus->dispatched[0]);
    }

    private function email(): Email
    {
        return (new Email())->from('noreply@example.com')->to('jdoe@example.com')->subject('Weekly report')->text('Body');
    }

    /**
     * @return MessageBusInterface&object{dispatched: list<object>}
     */
    private function recordingBus(): MessageBusInterface
    {
        return new class implements MessageBusInterface {
            /** @var list<object> */
            public array $dispatched = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->dispatched[] = $message;

                return Envelope::wrap($message, $stamps);
            }
        };
    }
}
