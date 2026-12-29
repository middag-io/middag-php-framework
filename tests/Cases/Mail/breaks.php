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
    'nothing is sent' => [
        ["{$mail}/Transport/RecipientReportingTransport.php", 'return $this->transport->send($message, $envelope);', 'return null;'],
    ],
];
