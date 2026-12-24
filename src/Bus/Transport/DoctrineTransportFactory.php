<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Transport;

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\PostgreSqlConnection;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Throwable;

/**
 * Symfony's {@see TransportFactoryInterface} for the `doctrine://` DSN
 * (`doctrine://default?table_name=queue`), over the container's single DBAL
 * connection.
 *
 * The bridge's own factory needs a `Doctrine\Persistence\ConnectionRegistry`,
 * and `doctrine/persistence` is only a dev requirement of the bridge. A
 * standalone host has one database connection, shared with the domain tables,
 * so this factory takes that connection and builds the bridge's own
 * {@see DoctrineTransport} (a {@see PostgreSqlConnection} on PostgreSQL unless
 * `use_notify` is false) with the serializer it is given. The only connection
 * name the DSN accepts is `default`.
 *
 * The transport is the bridge's {@see DoctrineTransport} with one rule more: only
 * the worker that holds a message finishes it. A worker that took longer than the
 * `redeliver_timeout`, and whose message was delivered to another one, does not
 * remove it, does not extend it and sends no retry of it.
 * `messenger_messages` holds a row only while the message is in flight (a pipe,
 * not a ledger).
 *
 * Under Moodle or WordPress this transport is the wrong answer even though it
 * works: it needs a second connection, a table outside `install.xml`/`dbDelta`
 * and it ignores `$CFG->prefix`. A host adapter refuses `doctrine://` there.
 *
 * It is registered with the tag `messenger.transport_factory` only when
 * `doctrine/dbal` and `symfony/doctrine-messenger` are installed
 * ({@see self::missingReason()} names the missing package).
 *
 * @implements TransportFactoryInterface<DoctrineTransport>
 *
 * @api
 */
final readonly class DoctrineTransportFactory implements TransportFactoryInterface
{
    /** The DSN scheme this factory answers to. */
    public const string SCHEME = 'doctrine://';

    /** The only connection name the DSN accepts. */
    public const string CONNECTION_NAME = 'default';

    /** Bridge's own default; named here so a host can show it. */
    public const string DEFAULT_TABLE = 'messenger_messages';

    public const string PACKAGE = 'symfony/doctrine-messenger';

    public const string DBAL_PACKAGE = 'doctrine/dbal';

    /**
     * @param null|DbalConnection $connection the container's single DBAL connection; null makes `createTransport()` throw
     */
    public function __construct(private ?DbalConnection $connection = null) {}

    /**
     * Why the `doctrine://` DSN cannot be built here, or `null` when it can.
     *
     * User-facing: the sentence is what a host prints when it degrades.
     */
    public static function missingReason(): ?string
    {
        if (!class_exists(DbalConnection::class)) {
            return 'the optional package ' . self::DBAL_PACKAGE . ' is not installed';
        }

        if (!class_exists(DoctrineTransport::class)) {
            return 'the optional package ' . self::PACKAGE . ' is not installed';
        }

        return null;
    }

    public static function isAvailable(): bool
    {
        return self::missingReason() === null;
    }

    /**
     * @param array<string, mixed> $options `use_notify` (default true, PostgreSQL only) plus the bridge's own options
     *
     * @throws InvalidArgumentException when the optional packages are absent or the DSN names a connection other than `default`
     * @throws TransportException       when no DBAL connection was given to the factory
     */
    public function createTransport(#[SensitiveParameter] string $dsn, #[SensitiveParameter] array $options, SerializerInterface $serializer): TransportInterface
    {
        $missing = self::missingReason();

        if ($missing !== null) {
            throw new InvalidArgumentException(sprintf('The "%s" transport is unavailable: %s.', self::SCHEME, $missing));
        }

        if (!$this->connection instanceof DbalConnection) {
            throw new TransportException(sprintf('The "%s" transport needs the container\'s %s, and none is bound.', self::SCHEME, DbalConnection::class));
        }

        $useNotify = ($options['use_notify'] ?? true) !== false;
        unset($options['transport_name'], $options['use_notify']);

        $configuration = PostgreSqlConnection::buildConfiguration($dsn, $options);

        if ($configuration['connection'] !== self::CONNECTION_NAME) {
            throw new InvalidArgumentException(sprintf(
                'The "%s" transport has one connection, named "%s"; the DSN names "%s".',
                self::SCHEME,
                self::CONNECTION_NAME,
                (string) $configuration['connection'],
            ));
        }

        $bridge = $useNotify && $this->isPostgreSql($this->connection)
            ? new PostgreSqlConnection($configuration, $this->connection)
            : new Connection($configuration, $this->connection);

        return new ClaimingDoctrineTransport(new ClaimingConnection($bridge, $this->connection), $serializer);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function supports(#[SensitiveParameter] string $dsn, #[SensitiveParameter] array $options): bool
    {
        return str_starts_with($dsn, self::SCHEME);
    }

    private function isPostgreSql(DbalConnection $connection): bool
    {
        // A platform lookup can open the connection, and a host that merely
        // builds the transport must not break on an unreachable database here.
        try {
            return $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        } catch (Throwable) {
            return false;
        }
    }
}
