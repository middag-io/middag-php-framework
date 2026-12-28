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
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

/**
 * An SMTP transport that says who was refused.
 *
 * Symfony's stops at the first recipient that the server refuses, and nothing is
 * sent to anybody. That stays, so a repetition writes to nobody twice. After such
 * a refusal this one asks the server about each recipient, with no message, and
 * throws a {@see RefusedRecipientsException} with all that it refuses for good. A
 * recipient that it only takes later, such as over a limit, is not one of them.
 *
 * @internal built by `MailerFactory`
 */
final readonly class RecipientReportingTransport implements TransportInterface
{
    public function __construct(private SmtpTransport $transport) {}

    public function __toString(): string
    {
        return (string) $this->transport;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            return $this->transport->send($message, $envelope);
        } catch (UnexpectedResponseException $refusal) {
            [$refused, $unknown] = $this->refused($refusal, $envelope ?? Envelope::create($message));

            if ([] === $refused) {
                throw self::withNoAddress($refusal);
            }

            $exception = new RefusedRecipientsException($refused, unknown: $unknown, reason: \sprintf('Nothing was sent to the others. The server answered %d.', $refusal->getCode()), code: $refusal->getCode());
            $exception->appendDebug($refusal->getDebug());

            throw $exception;
        }
    }

    /**
     * The recipients that the server refuses, or none when the refusal was not
     * of a recipient of this envelope or the server does not say it again. Then
     * the ones it was not asked about, because it left.
     *
     * @return array{list<Address>, list<Address>}
     */
    private function refused(UnexpectedResponseException $refusal, Envelope $envelope): array
    {
        $recipients = $envelope->getRecipients();
        preg_match_all('/> (RCPT TO:<.*>|DATA)$/m', $refusal->getDebug(), $commands);
        $last = end($commands[1]);

        if (!\in_array($last, array_map(self::command(...), $recipients), true)) {
            return [[], []];
        }

        // The same line as before: a listener may have given the sender, and the
        // server may have been told of addresses that are not ASCII.
        preg_match_all('/> (MAIL FROM:<.*>.*?)\r?$/m', $refusal->getDebug(), $senders);
        $refused = [];
        $unknown = $recipients;

        try {
            $this->transport->executeCommand(end($senders[1]) . "\r\n", [250]);

            foreach ($recipients as $index => $recipient) {
                try {
                    $this->transport->executeCommand(self::command($recipient) . "\r\n", [250, 251, 252]);
                    unset($unknown[$index]);
                } catch (UnexpectedResponseException $answer) {
                    if (\in_array($answer->getCode(), [0, 421], true)) {
                        throw $answer;
                    }

                    unset($unknown[$index]);

                    if ($answer->getCode() >= 500) {
                        $refused[] = $recipient;
                    }
                }
            }

            $this->transport->executeCommand("RSET\r\n", [250]);
        } catch (TransportExceptionInterface) {
            // The server left: what it said until here is what is known.
            $this->transport->stop();
        }

        return [$refused, array_values($unknown)];
    }

    /**
     * The same refusal without the text of the server, which repeats the address
     * and, some of them, the subject. The numbers say why, and `getDebug()` keeps
     * the whole conversation for who asks.
     */
    private static function withNoAddress(UnexpectedResponseException $refusal): UnexpectedResponseException
    {
        $detail = 1 === preg_match('/\b[245]\.\d{1,3}\.\d{1,3}\b/', $refusal->getMessage(), $status) ? ' ' . $status[0] : '';
        $exception = new UnexpectedResponseException(\sprintf('The mail server did not take the message. It answered %d%s.', $refusal->getCode(), $detail), $refusal->getCode());
        $exception->appendDebug($refusal->getDebug());

        return $exception;
    }

    private static function command(Address $recipient): string
    {
        return \sprintf('RCPT TO:<%s>', $recipient->getEncodedAddress());
    }
}
