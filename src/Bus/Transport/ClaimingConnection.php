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

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;
use Middag\Framework\Database\Internal\DriverFailure;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Exception\TransportException;

/**
 * The bridge's connection, where a message is finished only by the worker that
 * holds it (FW-008, Deliberate exceptions).
 *
 * The bridge removes a row by its id. A worker that took longer than the
 * `redeliver_timeout` then removes the row that another worker is handling, and
 * the message is lost when that one stops. Here the removal and the keepalive
 * also ask for the time the row was delivered at, which the second delivery
 * changed. Every time of one delivery counts, so a keepalive that a transaction
 * undoes does not take the row from its worker. On MySQL and PostgreSQL the
 * renewal has a connection of its own, because it comes from a signal in the
 * middle of the work: on the one of the application, a transaction of the handler
 * would hide it from the other workers, and `lastInsertId()` would answer 0 right
 * after an insert. A row read by its id, as `messenger:failed:remove` does, has no
 * delivery and is removed as the bridge does.
 *
 * Reading the queue stays with the connection it is given, because the bridge's
 * PostgreSQL one is final. The rest is inherited over the same configuration.
 *
 * @internal
 */
final class ClaimingConnection extends Connection
{
    /** @var array<string, DeliveryClaim> by the id of the row */
    private array $claims = [];

    private ?DbalConnection $renewals = null;

    public function __construct(private readonly Connection $source, DbalConnection $driverConnection)
    {
        parent::__construct($source->getConfiguration(), $driverConnection);
    }

    public function reset(): void
    {
        $this->closeRenewals();
        parent::reset();
        $this->source->reset();
    }

    /**
     * Called by symfony/doctrine-messenger from 8.2.
     */
    public function closeIfDisconnected(): bool
    {
        return method_exists($this->source, 'closeIfDisconnected') && $this->source->closeIfDisconnected();
    }

    /**
     * One row on 7.4, a list of at most `$fetchSize` rows from 8.1. Each is as it
     * was before this delivery, so `delivered_at` tells whether it is the first.
     *
     * @return null|array<array-key, mixed>
     */
    public function get(int $fetchSize = 1): ?array
    {
        $taken = $this->source->get(...\func_get_args());

        if ($taken === null) {
            return null;
        }

        foreach (isset($taken['id']) ? [$taken] : $taken as $row) {
            $this->claim((string) $row['id'], $row['delivered_at'] !== null);
        }

        return $taken;
    }

    public function ack(string $id): bool
    {
        return $this->finish($id) ?? parent::ack($id);
    }

    public function reject(string $id): bool
    {
        return $this->finish($id) ?? parent::reject($id);
    }

    public function keepalive(string $id, ?int $seconds = null): void
    {
        $claim = $this->claims[$id] ?? null;

        if (!$claim instanceof DeliveryClaim) {
            parent::keepalive($id, $seconds);

            return;
        }

        $timeout = (int) $this->configuration['redeliver_timeout'];
        // The queue offers the row again one redeliver_timeout after this time,
        // so more than that is asked for with a time that has not come yet.
        $beyond = max(0, ($seconds ?? 0) - $timeout);
        $deliveredAt = (new DateTimeImmutable('UTC'))->modify(sprintf('+%d seconds', $beyond));

        $renewed = $this->guarded(function () use ($claim, $deliveredAt): bool {
            $connection = $this->renewals();
            $held = $this->deliveredAt($claim, $connection);

            if (!$claim->has($held)) {
                return false;
            }

            $current = $this->driverConnection->convertToPHPValue($held, Types::DATETIME_IMMUTABLE);

            if ($current instanceof DateTimeImmutable && $current->format('Y-m-d H:i:s') >= $deliveredAt->format('Y-m-d H:i:s')) {
                // Already held for longer than this asks for.
                return true;
            }

            $value = $this->driverConnection->convertToDatabaseValue($deliveredAt, Types::DATETIME_IMMUTABLE);

            // No transaction, as in the bridge: this runs from a signal.
            if ($connection->update($claim->table, ['delivered_at' => $value], ['id' => $claim->id, 'delivered_at' => $held]) < 1) {
                return false;
            }

            // As the database writes it, as the first one was read.
            $claim->renew($this->deliveredAt($claim, $connection) ?? (string) $value);

            return true;
        });

        if (!$renewed && $beyond > 0) {
            // As the bridge says it: an alarm that comes after the redeliver_timeout comes too late.
            throw new TransportException(sprintf('Doctrine redeliver_timeout (%ds) cannot be smaller than the keepalive interval (%ds).', $timeout, (int) $seconds));
        }
    }

    public function claimOf(string $id): ?DeliveryClaim
    {
        return $this->claims[$id] ?? null;
    }

    /**
     * Whether the row still belongs to the delivery. The claim may be of another
     * queue of the same database: a failure transport asks about the queue the
     * message came from.
     */
    public function holds(DeliveryClaim $claim): bool
    {
        return $this->guarded(fn (): bool => $claim->has($this->deliveredAt($claim)));
    }

    /**
     * The time in the row now, or null when there is no row or nobody has it.
     */
    private function deliveredAt(DeliveryClaim $claim, ?DbalConnection $connection = null): ?string
    {
        $deliveredAt = ($connection ?? $this->driverConnection)->fetchOne(sprintf('SELECT delivered_at FROM %s WHERE id = ?', $claim->table), [$claim->id]);

        return is_string($deliveredAt) ? $deliveredAt : null;
    }

    /**
     * The connection of the renewals. SQLite has one writer at a time, and a
     * database in memory has one connection, so there it is the same one.
     *
     * It waits for a lock for one second. The work that holds the row of its own
     * message is stopped by the signal, so it would never let go of it; the renewal
     * is lost, and the next one comes in a minute.
     */
    private function renewals(): DbalConnection
    {
        $platform = $this->driverConnection->getDatabasePlatform();

        if (!$platform instanceof AbstractMySQLPlatform && !$platform instanceof PostgreSQLPlatform) {
            return $this->driverConnection;
        }

        if ($this->renewals instanceof DbalConnection) {
            return $this->renewals;
        }

        $connection = DriverManager::getConnection($this->driverConnection->getParams(), $this->driverConnection->getConfiguration());
        $connection->executeStatement($platform instanceof PostgreSQLPlatform
            ? "SET lock_timeout = '1s'"
            : 'SET SESSION innodb_lock_wait_timeout = 1, lock_wait_timeout = 1');

        return $this->renewals = $connection;
    }

    private function closeRenewals(): void
    {
        $this->renewals?->close();
        $this->renewals = null;
    }

    private function claim(string $id, bool $redelivered): void
    {
        $table = (string) $this->configuration['table_name'];
        $deliveredAt = $this->driverConnection->fetchOne(sprintf('SELECT delivered_at FROM %s WHERE id = ?', $table), [$id]);
        unset($this->claims[$id]);

        if (is_string($deliveredAt)) {
            $this->claims[$id] = new DeliveryClaim($table, $id, $deliveredAt, $redelivered);
        }
    }

    /**
     * @return null|bool whether the row was removed, or null when this connection did not deliver it
     */
    private function finish(string $id): ?bool
    {
        $claim = $this->claims[$id] ?? null;

        if (!$claim instanceof DeliveryClaim) {
            return null;
        }

        $removed = $this->guarded(function () use ($claim): bool {
            // A keepalive runs from a signal, so it can renew the time between
            // the reading and the removal: then it is read again.
            $before = null;

            while ($claim->has($held = $this->deliveredAt($claim)) && $held !== $before) {
                if ($this->driverConnection->delete($claim->table, ['id' => $claim->id, 'delivered_at' => $held]) > 0) {
                    return true;
                }

                $before = $held;
            }

            return false;
        });
        unset($this->claims[$id]);
        $this->closeRenewals();

        return $removed;
    }

    /**
     * The bridge's own wrapping: its receiver reads the previous exception to
     * decide whether to try again.
     *
     * @template T
     *
     * @param Closure(): T $query
     *
     * @return T
     */
    private function guarded(Closure $query): mixed
    {
        try {
            return $query();
        } catch (DbalException $dbalException) {
            $failure = DriverFailure::ofDoctrine($dbalException);

            throw new TransportException($failure->getMessage(), 0, $failure);
        }
    }
}
