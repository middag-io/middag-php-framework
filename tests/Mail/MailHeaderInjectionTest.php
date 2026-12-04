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

use Middag\Framework\Mail\Transport\AbstractHostTransport;
use Middag\Framework\Tests\Mail\Support\RecordingHostTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;

/**
 * @internal
 */
#[CoversClass(AbstractHostTransport::class)]
final class MailHeaderInjectionTest extends TestCase
{
    #[Test]
    #[DataProvider('lineBreaks')]
    public function aSubjectWithALineBreakIsRefusedBeforeSending(string $subject): void
    {
        $transport = new RecordingHostTransport();

        try {
            $transport->send($this->email()->subject($subject));
            $this->fail('A CR/LF subject must be refused.');
        } catch (TransportException $transportException) {
            $this->assertStringContainsString('Subject', $transportException->getMessage());
        }

        $this->assertSame([], $transport->delivered);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lineBreaks(): iterable
    {
        yield 'CRLF' => ["Hello\r\nBcc: evil@example.com"];

        yield 'LF' => ["Hello\nBcc: evil@example.com"];

        yield 'CR' => ["Hello\rBcc: evil@example.com"];
    }

    #[Test]
    public function aCustomHeaderValueWithALineBreakIsRefusedBeforeSending(): void
    {
        $transport = new RecordingHostTransport();
        $email = $this->email()->subject('ok');
        $email->getHeaders()->addTextHeader('X-Campaign', "a\r\nBcc: evil@example.com");

        $this->expectException(TransportException::class);

        try {
            $transport->send($email);
        } finally {
            $this->assertSame([], $transport->delivered);
        }
    }

    #[Test]
    public function aCleanMessageIsDelivered(): void
    {
        $transport = new RecordingHostTransport();

        $transport->send($this->email()->subject('Plain subject'));

        $this->assertCount(1, $transport->delivered);
    }

    private function email(): Email
    {
        return (new Email())->from('a@example.com')->to('b@example.com')->text('t');
    }
}
