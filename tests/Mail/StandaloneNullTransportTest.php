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
use Middag\Framework\Mail\Transport\DroppingTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Stringable;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mime\Email;

/**
 * @internal
 */
#[CoversClass(MailerFactory::class)]
#[CoversClass(DroppingTransport::class)]
final class StandaloneNullTransportTest extends TestCase
{
    #[Test]
    public function theDefaultMailerIsSymfonyMailerOverTheNullTransport(): void
    {
        $this->assertInstanceOf(Mailer::class, MailerFactory::create());
        $this->assertSame('null://', (string) MailerFactory::transport());
    }

    #[Test]
    public function sendingDropsTheMessageWithoutAnError(): void
    {
        $dispatcher = new EventDispatcher();
        $sent = [];
        $dispatcher->addListener(SentMessageEvent::class, static function (SentMessageEvent $event) use (&$sent): void {
            $sent[] = $event->getMessage();
        });

        MailerFactory::create(dispatcher: $dispatcher, logger: new NullLogger())->send((new Email())->from('a@example.com')->to('b@example.com')->subject('s')->text('t'));

        self::assertCount(1, $sent, 'the null transport reports the message as sent');
    }

    #[Test]
    public function eachMessageThatIsDroppedLeavesOneLineWithNoAddressAndNoSubject(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<mixed>}> */
            public array $lines = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->lines[] = [$level, (string) $message, $context];
            }
        };
        $mailer = MailerFactory::create(logger: $logger);
        $email = (new Email())->from('a@example.com')->to('ana@example.org')->cc('rui@example.org')->subject('Your receipt')->text('t');
        $email->getHeaders()->addIdHeader('Message-ID', 'receipt-1@example.com');

        $mailer->send($email);
        $mailer->send($email);

        self::assertCount(2, $logger->lines);
        self::assertSame([LogLevel::WARNING, ['message_id' => 'receipt-1@example.com', 'recipients' => 2]], [$logger->lines[0][0], $logger->lines[0][2]]);
        self::assertStringNotContainsString('example.org', serialize($logger->lines));
        self::assertStringNotContainsString('receipt"', serialize($logger->lines));
    }

    #[Test]
    public function withNoLoggerTheLineGoesToTheErrorLogOfPhp(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'mfw-mail-');
        $before = ini_set('error_log', $file);

        try {
            MailerFactory::create()->send((new Email())->from('a@example.com')->to('b@example.com')->subject('s')->text('t'));

            self::assertSame(1, substr_count((string) file_get_contents($file), 'An e-mail was dropped'));
        } finally {
            ini_set('error_log', (string) $before);
            unlink($file);
        }
    }
}
