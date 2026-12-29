<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use LogicException;
use Middag\Framework\Database\Internal\FailureReportingMiddleware;
use Middag\Framework\Mail\MailDestination;
use Middag\Framework\Mail\MailerFactory;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface as MessengerTransportInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The options of the standalone composition that must never be written into
 * the dumped container: the database URL, the mailer DSN and the Messenger
 * transport DSNs (a DSN that references the container aside, `%env()%` or
 * `%parameter%`, which the dump holds as that reference). The composition
 * sets this object as the synthetic service `middag.standalone.options` on
 * every boot, and the definitions that need a value are built by its factory
 * methods.
 *
 * @internal
 */
final readonly class StandaloneSecrets
{
    public const string SERVICE_ID = 'middag.standalone.options';

    public function __construct(
        #[SensitiveParameter]
        private ?string $databaseUrl,
        #[SensitiveParameter]
        private string $mailerDsn,
        /** @var array<string, string> transport name => DSN */
        #[SensitiveParameter]
        private array $transportDsns = [],
        /** It has the address of a person. */
        #[SensitiveParameter]
        private ?MailDestination $mailDestination = null,
    ) {}

    public function mailDestination(): MailDestination
    {
        return $this->mailDestination ?? MailDestination::only(null);
    }

    /**
     * The Messenger transport `$name`, built by the transport factory from the
     * DSN given on this boot, so the dumped definition holds no DSN. A `%%` is
     * read as `%`, as the container reads it in a definition argument.
     *
     * The serializer stays the third argument, where it is in the definition
     * of `messenger.transport_factory::createTransport()`: the compile checks
     * of FW-008 read it there.
     *
     * @param array<string, mixed>                                   $options
     * @param TransportFactoryInterface<MessengerTransportInterface> $factory
     *
     * @throws LogicException when no DSN was given for the transport
     */
    public function messengerTransport(string $name, array $options, SerializerInterface $serializer, TransportFactoryInterface $factory): MessengerTransportInterface
    {
        if (!isset($this->transportDsns[$name])) {
            throw new LogicException(\sprintf('The standalone composition has no DSN for the transport "%s".', $name));
        }

        return $factory->createTransport(str_replace('%%', '%', $this->transportDsns[$name]), $options, $serializer);
    }

    public function mailerTransport(?EventDispatcherInterface $dispatcher = null, ?LoggerInterface $logger = null): TransportInterface
    {
        return MailerFactory::transport($this->mailerDsn, $dispatcher, $logger);
    }

    /**
     * The one DBAL connection of the composition.
     *
     * @throws LogicException when no database URL was given or doctrine/dbal is not installed
     */
    public function connection(): Connection
    {
        if (null === $this->databaseUrl) {
            throw new LogicException('The standalone composition has no "databaseUrl" option, so it has no database connection.');
        }

        if (!class_exists(DriverManager::class)) {
            throw new LogicException('The "databaseUrl" option needs doctrine/dbal; run "composer require doctrine/dbal".');
        }

        $configuration = (new Configuration())->setMiddlewares([new FailureReportingMiddleware()]);

        return DriverManager::getConnection((new DsnParser())->parse($this->databaseUrl), $configuration);
    }
}
