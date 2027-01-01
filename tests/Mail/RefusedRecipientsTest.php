<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Mail;

use Middag\Framework\Mail\MailerFactory;
use Middag\Framework\Mail\RefusedRecipientsException;
use Middag\Framework\Mail\Transport\RecipientReportingTransport;
use Middag\Framework\Tests\Http\Client\Support\ServerProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * With no host, the sending says who was refused, over a real SMTP connection.
 *
 * @internal
 */
#[CoversClass(RecipientReportingTransport::class)]
#[CoversClass(RefusedRecipientsException::class)]
#[CoversClass(MailerFactory::class)]
final class RefusedRecipientsTest extends TestCase
{
    private ?ServerProcess $server = null;

    private string $log = '';

    protected function setUp(): void
    {
        if (!\function_exists('proc_open')) {
            self::markTestSkipped('proc_open is unavailable.');
        }

        $this->log = (string) tempnam(sys_get_temp_dir(), 'mfw-smtp-');
        $port = ServerProcess::freePort();
        $this->server = new ServerProcess([\PHP_BINARY, __DIR__ . '/Support/smtp_server.php', (string) $port, $this->log], $port);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        @unlink($this->log);
    }

    #[Test]
    public function itSaysEachRecipientThatWasRefusedAndSendsNothing(): void
    {
        $transport = MailerFactory::transport($this->dsn());

        try {
            $transport->send($this->email('ana@example.org', 'no-rui@example.org', 'eva@example.org', 'no-leo@example.org'));
            self::fail('Two recipients are refused.');
        } catch (RefusedRecipientsException $refusedRecipientsException) {
            self::assertSame(['no-rui@example.org', 'no-leo@example.org'], self::addresses($refusedRecipientsException->refused));
            self::assertSame([[], []], [$refusedRecipientsException->delivered, $refusedRecipientsException->unknown]);
            self::assertSame(550, $refusedRecipientsException->getCode());
            self::assertStringNotContainsString('example.org', (string) $refusedRecipientsException->getMessage());
            self::assertStringContainsString('RCPT TO:<no-rui@example.org>', $refusedRecipientsException->getDebug());
        }

        self::assertNotContains('DATA', $this->commands());

        // The connection is ready for who is left.
        $transport->send($this->email('ana@example.org', 'eva@example.org'));

        self::assertContains('Subject: Your receipt', $this->commands());
        self::assertNotContains('RCPT TO:<no-rui@example.org>', \array_slice($this->commands(), -5));
    }

    #[Test]
    public function itTellsTheOneRecipientToo(): void
    {
        $this->expectExceptionObject(new RefusedRecipientsException([new Address('no-rui@example.org')], reason: 'Nothing was sent to the others. The server answered 550.', code: 550));

        MailerFactory::create($this->dsn())->send($this->email('no-rui@example.org'));
    }

    #[Test]
    public function aRefusalThatIsNotOfARecipientStaysAsItIs(): void
    {
        $this->expectException(UnexpectedResponseException::class);
        $this->expectExceptionMessage('It answered 553 5.7.1.');

        MailerFactory::transport($this->dsn())->send($this->email('no-rui@example.org')->from('refused@example.com'));
    }

    /**
     * A listener sends everything to one safe address: nobody else is asked about.
     */
    #[Test]
    public function aRecipientThatAListenerTookAwayIsNotAskedAbout(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(MessageEvent::class, static function (MessageEvent $event): void {
            $event->getEnvelope()->setRecipients([new Address('no-safe@example.org')]);
        });

        try {
            MailerFactory::transport($this->dsn(), $dispatcher)->send($this->email('ana@example.org'));
            self::fail('The safe address is refused.');
        } catch (TransportExceptionInterface $transportException) {
            self::assertNotInstanceOf(RefusedRecipientsException::class, $transportException);
        }

        self::assertStringNotContainsString('ana@example.org', implode("\n", $this->commands()));
    }

    #[Test]
    public function aRecipientThatTheServerTakesLaterIsNotRefused(): void
    {
        try {
            MailerFactory::transport($this->dsn())->send($this->email('no-rui@example.org', 'later-ana@example.org', 'eva@example.org'));
            self::fail('One recipient is refused.');
        } catch (RefusedRecipientsException $refusedRecipientsException) {
            self::assertSame(['no-rui@example.org'], self::addresses($refusedRecipientsException->refused));
        }

        try {
            MailerFactory::transport($this->dsn())->send($this->email('eva@example.org', 'later-ana@example.org'));
            self::fail('Nothing was sent.');
        } catch (UnexpectedResponseException $refusal) {
            self::assertSame(452, $refusal->getCode());
            self::assertStringContainsString('It answered 452', $refusal->getMessage());
            self::assertStringNotContainsString('@', (string) $refusal, 'neither the text nor a previous one has an address');
            self::assertStringContainsString('later-ana@example.org', $refusal->getDebug());
        }
    }

    #[Test]
    public function whoWasNotAskedAboutWhenTheServerLeavesIsNotRefused(): void
    {
        $transport = MailerFactory::transport($this->dsn());

        try {
            $transport->send($this->email('no-rui@example.org', 'leave-1@example.org', 'leave-2@example.org', 'eva@example.org'));
            self::fail('Two recipients are refused.');
        } catch (RefusedRecipientsException $refusedRecipientsException) {
            self::assertSame(['no-rui@example.org', 'leave-1@example.org'], self::addresses($refusedRecipientsException->refused));
            self::assertSame(['leave-2@example.org', 'eva@example.org'], self::addresses($refusedRecipientsException->unknown));
        }

        $transport->send($this->email('eva@example.org'));
        self::assertContains('Subject: Your receipt', $this->commands(), 'a new connection was opened');
    }

    /**
     * The server hears the same sender again, with what it was told of the message.
     */
    #[Test]
    public function theQuestionHasTheSenderOfAListenerAndSaysThatAnAddressIsNotAscii(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(MessageEvent::class, static function (MessageEvent $event): void {
            $message = $event->getMessage();
            self::assertInstanceOf(Email::class, $message);
            $message->from('shop@example.com');
        });
        $message = (new Email())->to('josé@example.org', 'no-rui@example.org')->subject('Your receipt')->text('Thank you');

        try {
            MailerFactory::transport($this->dsn(), $dispatcher)->send($message);
            self::fail('One recipient is refused.');
        } catch (RefusedRecipientsException $refusedRecipientsException) {
            self::assertSame(['no-rui@example.org'], self::addresses($refusedRecipientsException->refused));
        }

        $senders = array_values(array_filter($this->commands(), static fn (string $line): bool => str_starts_with($line, 'MAIL FROM')));
        self::assertCount(2, $senders);
        self::assertSame($senders[0], $senders[1]);
        self::assertStringContainsString('shop@example.com', $senders[1]);
        self::assertStringContainsString('SMTPUTF8', $senders[1]);
    }

    private function dsn(): string
    {
        return 'smtp://127.0.0.1:' . $this->server?->port;
    }

    private function email(string ...$to): Email
    {
        return (new Email())->from('shop@example.com')->to(...$to)->subject('Your receipt')->text('Thank you');
    }

    /**
     * @return list<string>
     */
    private function commands(): array
    {
        return file($this->log, \FILE_IGNORE_NEW_LINES) ?: [];
    }

    /**
     * @param list<Address> $addresses
     *
     * @return list<string>
     */
    private static function addresses(array $addresses): array
    {
        return array_map(static fn (Address $address): string => $address->getAddress(), $addresses);
    }
}
