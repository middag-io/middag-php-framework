<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Mail\Transport;

use Middag\Framework\Mail\RefusedRecipientsException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\HeaderInterface;

/**
 * Base class of a host mail transport (FW-023): the host delivers by
 * implementing {@see self::deliver()} and everything that must hold before the
 * host function is reached is checked here, so nothing is sent or partly sent
 * on a refusal.
 *
 * Checks, in order: the original message is an {@see Email}; every envelope
 * recipient is in {@see self::acceptedRecipients()} (a Bcc header counts as an
 * envelope recipient); the subject and every header value contain no CR or LF.
 * Symfony encodes a CR/LF subject (RFC 2047) instead of refusing it, and a host
 * function receives the subject as a plain string, so this transport refuses it.
 *
 * Events (MessageEvent, SentMessageEvent, FailedMessageEvent) come from
 * {@see AbstractTransport::send()}.
 *
 * @api
 */
abstract class AbstractHostTransport extends AbstractTransport
{
    /**
     * The recipients the host can deliver to. Default: To plus Cc. A host
     * overrides it with what it can really deliver (for example no Cc).
     *
     * @return list<Address>
     */
    protected function acceptedRecipients(Email $email): array
    {
        return array_values([...$email->getTo(), ...$email->getCc()]);
    }

    /**
     * Hand the validated message to the host. Throw {@see TransportException}
     * for anything the host cannot do; never drop silently.
     *
     * When the host says which recipients it refused, throw
     * {@see RefusedRecipientsException} with them. Put in `unknown` the ones of
     * whom the host says nothing, and never guess who was refused.
     */
    abstract protected function deliver(Email $email, Envelope $envelope): void;

    final protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();

        if (!$original instanceof Email) {
            throw new TransportException(\sprintf('The host transport only sends "%s", got "%s".', Email::class, $original::class));
        }

        $envelope = $message->getEnvelope();
        $accepted = [];
        foreach ($this->acceptedRecipients($original) as $address) {
            $accepted[strtolower($address->getAddress())] = true;
        }
        $refused = array_values(array_filter(
            $envelope->getRecipients(),
            static fn (Address $recipient): bool => !isset($accepted[strtolower($recipient->getAddress())]),
        ));

        if ([] !== $refused) {
            throw new RefusedRecipientsException($refused, reason: 'The host transport cannot deliver to the refused ones, and nothing was sent to the others.');
        }

        $this->assertNoLineBreaks($original);

        $this->deliver($original, $envelope);
    }

    private function assertNoLineBreaks(Email $email): void
    {
        $subject = $email->getSubject();
        if (null !== $subject && 1 === preg_match('/[\r\n]/', $subject)) {
            throw new TransportException('The host transport refuses a CR or LF in the "Subject" header.');
        }

        /** @var HeaderInterface $header */
        foreach ($email->getHeaders()->all() as $header) {
            $body = $header->getBody();
            if (\is_string($body) && 1 === preg_match('/[\r\n]/', $body)) {
                throw new TransportException(\sprintf('The host transport refuses a CR or LF in the "%s" header.', $header->getName()));
            }
        }
    }
}
