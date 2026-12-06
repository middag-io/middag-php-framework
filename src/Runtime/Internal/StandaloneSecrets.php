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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use LogicException;
use Middag\Framework\Mail\MailerFactory;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The options of the standalone composition that must never be written into
 * the dumped container: the database URL and the mailer DSN. The composition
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
    ) {}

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

        return DriverManager::getConnection((new DsnParser())->parse($this->databaseUrl));
    }
}
