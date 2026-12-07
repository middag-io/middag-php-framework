<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Mail;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Builds the Symfony mailer the framework binds (FW-023): `Mailer` over a
 * transport, `null://null` by default so mail is dropped without an error on
 * the standalone. The framework never reads mail credentials from the
 * environment; a component passes its own DSN.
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
        return Transport::fromDsn($dsn, $dispatcher, null, $logger);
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
