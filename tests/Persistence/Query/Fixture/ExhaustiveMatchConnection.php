<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Query\Fixture;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\Framework\Database\Enum\Capability;

/**
 * An adapter written before `Capability::UpdateLimit` existed, whose
 * supports() matches the cases it knew with no `default => false` arm, as a
 * host adapter may: the new case throws `UnhandledMatchError`.
 *
 * @internal
 */
final readonly class ExhaustiveMatchConnection implements ConnectionAdapterInterface
{
    public function __construct(private ConnectionAdapterInterface $inner) {}

    public function supports(Capability $feature): bool
    {
        // @phpstan-ignore match.unhandled
        return match ($feature) {
            Capability::Transactions, Capability::Streaming => true,
            Capability::JsonWhere, Capability::Returning, Capability::Upsert, Capability::SchemaDiff, Capability::RowLock => false,
        };
    }

    public function dialect(): SqlDialectInterface
    {
        return $this->inner->dialect();
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->inner->execute($sql, $params);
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
}
