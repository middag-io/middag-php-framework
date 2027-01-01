<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Mail\Transport;

use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Middag\Framework\Mail\MailDestination;
use Middag\Framework\Mail\UnsendableEmailException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\LogicException as MimeLogicException;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;

/**
 * What holds for every e-mail of the application, whoever delivers it. It is
 * around the transport that the container binds, the one of a host too:
 *
 * - a subject with a line break and a page with no plain text are refused;
 * - out of production, the message goes to {@see MailDestination::$safe} and to
 *   nobody else, or does not go;
 * - each message that the transport accepted leaves one line in the log, with its
 *   id and for how many people it was, and neither an address nor the subject.
 *
 * A listener of `MessageEvent` runs after this, inside the transport: one that
 * gives the message another envelope chooses who receives it.
 *
 * @internal
 */
final readonly class ApplicationTransport implements TransportInterface
{
    public function __construct(
        private TransportInterface $transport,
        private MailDestination $destination,
        private ?LoggerInterface $logger = null,
    ) {}

    public function __toString(): string
    {
        return (string) $this->transport;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        self::assertSendable($message);
        $message = clone $message;
        $line = ['message_id' => self::idOf($message)];

        // It sends nothing to anybody, and says so in a line of its own.
        if (str_starts_with((string) $this->transport, 'null://')) {
            return $this->transport->send($message, $envelope);
        }

        if (!$this->destination->isProduction) {
            if (!$this->destination->safe instanceof Address) {
                ($this->logger ?? new ErrorLogFallbackLogger('mail'))->warning('An e-mail was not sent: this is not the production, and no address was declared to receive it. Message {message_id}.', $line);

                return null;
            }

            $envelope = self::redirect($message, $envelope, $this->destination->safe);
        }

        $sent = $this->transport->send($message, $envelope);

        if ($sent instanceof SentMessage) {
            $line['recipients'] = \count($sent->getEnvelope()->getRecipients());
            $this->logger?->info('An e-mail was accepted. Message {message_id}, for {recipients} recipient(s).', $line);
        }

        return $sent;
    }

    private static function assertSendable(RawMessage $message): void
    {
        $subject = $message instanceof Message ? $message->getHeaders()->get('Subject')?->getBody() : null;

        if (\is_string($subject) && preg_match('/[\r\n]/', $subject) === 1) {
            throw UnsendableEmailException::lineBreak();
        }

        // A message of a template is written later, and then it has no page yet.
        if ($message instanceof Email && self::isWritten($message->getHtmlBody()) && !self::isWritten($message->getTextBody())) {
            throw UnsendableEmailException::textRequired();
        }
    }

    /**
     * @param null|resource|string $body
     */
    private static function isWritten(mixed $body): bool
    {
        return \is_string($body) ? trim($body) !== '' : $body !== null;
    }

    /**
     * The id goes in the message before it leaves, so the line of the log has the
     * same one that the person received. A server may give another of its own.
     */
    private static function idOf(RawMessage $message): string
    {
        if (!$message instanceof Message) {
            return 'unknown';
        }

        $headers = $message->getHeaders();

        if (!$headers->has('Message-ID')) {
            try {
                $headers->addIdHeader('Message-ID', $message->generateMessageId());
            } catch (MimeLogicException) {
                // It has no sender, and the transport says so.
                return 'unknown';
            }
        }

        $id = $headers->get('Message-ID')?->getBody();

        return implode(',', \is_array($id) ? $id : [(string) $id]);
    }

    /**
     * The headers too: a transport over an API, and the one of a host, read the
     * people from them.
     */
    private static function redirect(RawMessage $message, ?Envelope $envelope, Address $safe): Envelope
    {
        $envelope ??= Envelope::create($message);
        $sender = $envelope->getSender();

        if ($message instanceof Message) {
            self::address($message->getHeaders(), $safe);
        }

        return new Envelope($sender, [$safe]);
    }

    private static function address(Headers $headers, Address $safe): void
    {
        foreach (['To', 'Cc', 'Bcc'] as $name) {
            $headers->remove($name);
        }

        $headers->addMailboxListHeader('To', [$safe]);
    }
}
