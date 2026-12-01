<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Query\Fixture;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\Enum\Capability;

/**
 * Connection double for a host that does not report affected rows: it
 * delegates everything to a real connection but `execute()` always returns 0,
 * after running the statement.
 *
 * @internal
 */
final readonly class ZeroCountConnection implements ConnectionAdapterInterface
{
    public function __construct(private ConnectionAdapterInterface $inner) {}

    public function execute(string $sql, array $params = []): int
    {
        $this->inner->execute($sql, $params);

        return 0;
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
        return $this->inner->transaction($work);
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
        return $this->inner->supports($feature);
    }

    public function dialect(): SqlDialectInterface
    {
        return $this->inner->dialect();
    }
}
