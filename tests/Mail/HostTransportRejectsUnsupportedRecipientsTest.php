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

use Middag\Framework\Mail\RefusedRecipientsException;
use Middag\Framework\Mail\Transport\AbstractHostTransport;
use Middag\Framework\Tests\Mail\Support\RecordingHostTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * @internal
 */
#[CoversClass(AbstractHostTransport::class)]
final class HostTransportRejectsUnsupportedRecipientsTest extends TestCase
{
    #[Test]
    public function aBccHeaderIsRefusedByTheDefaultAcceptedList(): void
    {
        $transport = new RecordingHostTransport();
        $email = (new Email())->from('a@example.com')->to('b@example.com')->bcc('hidden@example.com')->subject('s')->text('t');

        try {
            $transport->send($email);
            $this->fail('A Bcc recipient must be refused.');
        } catch (RefusedRecipientsException $refusedRecipientsException) {
            $this->assertEquals([new Address('hidden@example.com')], $refusedRecipientsException->refused);
            $this->assertSame([[], []], [$refusedRecipientsException->delivered, $refusedRecipientsException->unknown]);
            $this->assertStringNotContainsString('hidden@example.com', $refusedRecipientsException->getMessage());
        }

        $this->assertSame([], $transport->delivered);
    }

    #[Test]
    public function aRecipientAddedOnlyThroughTheEnvelopeIsRefused(): void
    {
        $transport = new RecordingHostTransport();
        $email = (new Email())->from('a@example.com')->to('b@example.com')->subject('s')->text('t');
        $envelope = new Envelope(new Address('a@example.com'), [new Address('b@example.com'), new Address('extra@example.com')]);

        $this->expectException(RefusedRecipientsException::class);

        try {
            $transport->send($email, $envelope);
        } finally {
            $this->assertSame([], $transport->delivered);
        }
    }

    #[Test]
    public function aHostCanNarrowTheAcceptedListAndCcIsThenRefused(): void
    {
        $transport = new RecordingHostTransport();
        $transport->accepted = [new Address('b@example.com')];

        $email = (new Email())->from('a@example.com')->to('b@example.com')->cc('c@example.com')->subject('s')->text('t');

        $this->expectException(RefusedRecipientsException::class);

        try {
            $transport->send($email);
        } finally {
            $this->assertSame([], $transport->delivered);
        }
    }

    #[Test]
    public function toAndCcAreDeliveredByDefault(): void
    {
        $transport = new RecordingHostTransport();
        $email = (new Email())->from('a@example.com')->to('b@example.com')->cc('c@example.com')->subject('s')->text('t');

        $transport->send($email);

        $this->assertCount(1, $transport->delivered);
    }
}
