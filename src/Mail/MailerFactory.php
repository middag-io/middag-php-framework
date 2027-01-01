<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Mail;

use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Middag\Framework\Mail\Transport\DroppingTransport;
use Middag\Framework\Mail\Transport\OwnFailureTransport;
use Middag\Framework\Mail\Transport\RecipientReportingTransport;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Builds the Symfony mailer the framework binds (FW-023): `Mailer` over a
 * transport, `null://null` by default so mail is dropped without an error on
 * the standalone. Each message dropped there leaves one warning in the log, in the
 * error log of PHP when no logger is given. The framework never reads mail credentials from the
 * environment; a component passes its own DSN.
 *
 * Over one SMTP server, a refusal of recipients is a {@see RefusedRecipientsException},
 * which names them, and nothing was sent to the others. The text of an error of
 * sending is ours, whatever transport the DSN names, and `getDebug()` has the rest.
 *
 * @api
 */
final class MailerFactory
{
    public const string DEFAULT_DSN = 'null://null';

    public static function transport(
        string $dsn = self::DEFAULT_DSN,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ): TransportInterface {
        $transport = Transport::fromDsn($dsn, $dispatcher, null, $logger);

        return match (true) {
            $transport instanceof NullTransport => new DroppingTransport($dispatcher, $logger ?? new ErrorLogFallbackLogger('mail')),
            $transport instanceof SmtpTransport => new RecipientReportingTransport($transport),
            default => new OwnFailureTransport($transport),
        };
    }

    public static function create(
        string $dsn = self::DEFAULT_DSN,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        ?MessageBusInterface $bus = null,
    ): MailerInterface {
        return new Mailer(self::transport($dsn, $dispatcher, $logger), $bus, $dispatcher);
    }

    /**
     * Mailer over a host transport.
     */
    public static function over(
        TransportInterface $transport,
        ?EventDispatcherInterface $dispatcher = null,
        ?MessageBusInterface $bus = null,
    ): MailerInterface {
        return new Mailer($transport, $bus, $dispatcher);
    }
}
