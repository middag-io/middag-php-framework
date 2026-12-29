<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$mail = 'src/Mail';

return [
    'a message is dropped in silence' => [
        ["{$mail}/MailerFactory.php", '$transport instanceof NullTransport => new DroppingTransport($dispatcher, $logger ?? new ErrorLogFallbackLogger(\'mail\')),', ''],
    ],
    'the refusal of a server says the address' => [
        ["{$mail}/MailerFactory.php", '$transport instanceof SmtpTransport => new RecipientReportingTransport($transport),', ''],
    ],
    'the transport of a host takes a line break' => [
        'by' => ['m09 host'],
        ["{$mail}/Transport/AbstractHostTransport.php", '$this->assertNoLineBreaks($original);', ''],
    ],
    'with the mail off, the sending is a failure' => [
        'by' => ['m17'],
        ["{$mail}/Transport/DroppingTransport.php", '$this->getLogger()->warning(', 'throw new \Symfony\Component\Mailer\Exception\TransportException(\'The mail is off.\'); $this->getLogger()->warning('],
    ],
    'nothing is sent' => [
        ["{$mail}/Transport/RecipientReportingTransport.php", 'return $this->transport->send($message, $envelope);', 'return null;'],
    ],
    'a page with no plain text goes' => [
        'by' => ['m12'],
        ["{$mail}/Transport/ApplicationTransport.php", 'throw UnsendableEmailException::textRequired();', ''],
    ],
    'a line break in the subject goes by a mail server' => [
        'by' => ['m09 server'],
        ["{$mail}/Transport/ApplicationTransport.php", 'throw UnsendableEmailException::lineBreak();', ''],
    ],
    'a message that was taken leaves no line' => [
        'by' => ['m16'],
        ["{$mail}/Transport/ApplicationTransport.php", 'if ($sent instanceof SentMessage) {', 'if (false) {'],
    ],
];
