<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\Enum\Capability;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Exception\MiddagPersistenceException;

/**
 * A connection that claims every capability, reports a failed transaction as done,
 * and calls every broken constraint a repeated key.
 *
 * @internal
 */
final readonly class OverClaimingConnection implements ConnectionAdapterInterface
{
    public function __construct(private PdoConnectionAdapter $inner) {}

    public function execute(string $sql, array $params = []): int
    {
        try {
            return $this->inner->execute($sql, $params);
        } catch (MiddagPersistenceException $middagPersistenceException) {
            if ('23000' === (string) $middagPersistenceException->getPrevious()?->getCode()) {
                throw new MiddagDuplicateRecordException('A record with this key is already there.', 0, $middagPersistenceException);
            }

            throw $middagPersistenceException;
        }
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        return $this->inner->fetch($sql, $params);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->inner->fetchAll($sql, $params);
    }

    public function transaction(callable $work): mixed
    {
        try {
            return $this->inner->transaction($work);
        } catch (MiddagPersistenceException) {
            return null;
        }
    }

    public function insert(string $table, array $record): int
    {
        return $this->inner->insert($table, $record);
    }

    public function update(string $table, array $record): void
    {
        $this->inner->update($table, $record);
    }

    public function delete(string $table, array $conditions): void
    {
        $this->inner->delete($table, $conditions);
    }

    public function find(string $table, array $conditions): ?array
    {
        return $this->inner->find($table, $conditions);
    }

    public function findAll(string $table, array $conditions = []): array
    {
        return $this->inner->findAll($table, $conditions);
    }

    public function cursor(string $sql, array $params = []): iterable
    {
        return $this->inner->cursor($sql, $params);
    }

    public function supports(Capability $feature): bool
    {
        return true;
    }

    public function dialect(): SqlDialectInterface
    {
        return $this->inner->dialect();
    }
}
