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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

/**
 * @internal
 */
#[CoversClass(AbstractHostTransport::class)]
final class HostTransportRejectsRawMessageTest extends TestCase
{
    #[Test]
    public function aRawMessageWithAnExplicitEnvelopeIsRefusedBeforeSending(): void
    {
        $transport = new RecordingHostTransport();
        $envelope = new Envelope(new Address('a@example.com'), [new Address('b@example.com')]);

        try {
            $transport->send(new RawMessage("Subject: x\r\n\r\nbody"), $envelope);
            $this->fail('A non-Email message must be refused.');
        } catch (TransportException $transportException) {
            $this->assertStringContainsString(RawMessage::class, $transportException->getMessage());
        }

        $this->assertSame([], $transport->delivered);
    }
}
