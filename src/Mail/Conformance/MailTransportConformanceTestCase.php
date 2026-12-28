<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Mail\Conformance;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * The mail transport conformance kit (FW-023, FW-024): every host that delivers
 * mail through its own {@see TransportInterface} extends this class and supplies
 * a transport plus the list of what reached the host.
 *
 * `createTransport()` returns a fresh transport on each call, wired so that
 * every delivery shows up in `delivered()`. `acceptedRecipients()` lists the
 * addresses the host can deliver to.
 *
 * @api
 */
abstract class MailTransportConformanceTestCase extends TestCase
{
    private const string SENDER = 'sender@example.com';

    private const string OUTSIDER = 'outsider@unsupported.invalid';

    #[Test]
    final public function anEmailToAnAcceptedRecipientIsDeliveredOnce(): void
    {
        $transport = $this->createTransport();

        $transport->send($this->email($this->accepted()));

        $this->assertCount(1, $this->delivered());
    }

    #[Test]
    final public function aRawMessageThatIsNotAnEmailIsRefusedAndNothingIsDelivered(): void
    {
        $transport = $this->createTransport();

        try {
            $transport->send(new RawMessage("Subject: x\r\n\r\nbody"), new Envelope(new Address(self::SENDER), [new Address($this->accepted())]));
            $this->fail('A RawMessage that is not an Email must be refused.');
        } catch (TransportException) {
            $this->assertSame([], $this->delivered());
        }
    }

    #[Test]
    final public function anEnvelopeRecipientOutsideTheAcceptedListIsRefusedAndNothingIsDelivered(): void
    {
        $transport = $this->createTransport();
        $envelope = new Envelope(new Address(self::SENDER), [new Address($this->accepted()), new Address(self::OUTSIDER)]);

        try {
            $transport->send($this->email($this->accepted()), $envelope);
            $this->fail('A recipient the host cannot deliver to must be refused.');
        } catch (TransportExceptionInterface) {
            $this->assertSame([], $this->delivered(), 'Nothing may be delivered, not even in part.');
        }
    }

    #[Test]
    final public function theTransportStringIsNotEmptyAndCarriesNoCredential(): void
    {
        $label = (string) $this->createTransport();

        $this->assertNotSame('', $label);
        $this->assertDoesNotMatchRegularExpression('#://[^/\s]*:[^/\s]*@#', $label);
    }

    /**
     * A fresh transport whose deliveries are visible through {@see self::delivered()}.
     */
    abstract protected function createTransport(): TransportInterface;

    /**
     * What reached the host since the transport was created.
     *
     * @return list<object>
     */
    abstract protected function delivered(): array;

    /**
     * Addresses the host can deliver to (at least one).
     *
     * @return list<string>
     */
    abstract protected function acceptedRecipients(): array;

    private function accepted(): string
    {
        $accepted = $this->acceptedRecipients();
        $this->assertNotSame([], $accepted, 'acceptedRecipients() must list at least one address.');

        return $accepted[0];
    }

    private function email(string $to): Email
    {
        return (new Email())->from(self::SENDER)->to($to)->subject('Conformance')->text('body');
    }
}
