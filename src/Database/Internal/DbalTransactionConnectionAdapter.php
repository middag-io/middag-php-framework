<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Internal;

use Doctrine\DBAL\Connection;
use LogicException;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\Enum\Capability;
use Middag\Framework\Database\PdoConnectionAdapter;
use PDO;

/**
 * The connection of the standalone composition: {@see PdoConnectionAdapter}
 * over the native PDO of a DBAL connection, with the transaction opened on the
 * DBAL connection.
 *
 * DBAL counts the transactions it opens. One opened on the PDO behind its back
 * made DBAL try to open a second one as soon as something else used it, such
 * as a dispatch to `doctrine://`, and PDO refused it. Opened here, that second
 * one is a savepoint of the first, and so is a nested {@see self::transaction()}.
 *
 * @internal
 */
final readonly class DbalTransactionConnectionAdapter implements ConnectionAdapterInterface
{
    private PdoConnectionAdapter $adapter;

    public function __construct(private Connection $connection)
    {
        $pdo = $connection->getNativeConnection();

        if (!$pdo instanceof PDO) {
            throw new LogicException(sprintf('The database connection needs a PDO driver, and this one gives %s.', get_debug_type($pdo)));
        }

        $this->adapter = new PdoConnectionAdapter($pdo);
    }

    public function transaction(callable $work): mixed
    {
        return $this->connection->transactional(fn (): mixed => $work($this));
    }

    public function supports(Capability $feature): bool
    {
        return $this->adapter->supports($feature);
    }

    public function dialect(): SqlDialectInterface
    {
        return $this->adapter->dialect();
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->adapter->execute($sql, $params);
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        return $this->adapter->fetch($sql, $params);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->adapter->fetchAll($sql, $params);
    }

    public function insert(string $table, array $record): int
    {
        return $this->adapter->insert($table, $record);
    }

    public function update(string $table, array $record): void
    {
        $this->adapter->update($table, $record);
    }

    public function delete(string $table, array $conditions): void
    {
        $this->adapter->delete($table, $conditions);
    }

    public function find(string $table, array $conditions): ?array
    {
        return $this->adapter->find($table, $conditions);
    }

    public function findAll(string $table, array $conditions = []): array
    {
        return $this->adapter->findAll($table, $conditions);
    }

    public function cursor(string $sql, array $params = []): iterable
    {
        return $this->adapter->cursor($sql, $params);
    }
}
