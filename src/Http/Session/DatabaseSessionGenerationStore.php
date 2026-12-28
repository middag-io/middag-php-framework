<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Session;

use Middag\Framework\Database\Attribute\Column;
use Middag\Framework\Database\Attribute\Key;
use Middag\Framework\Database\Attribute\Table;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\Framework\Http\Contract\SessionGenerationStoreInterface;

/**
 * Keeps the generation of the sessions of each person in the application's
 * database, so every machine reads the same number.
 *
 * It is not bound by default, because its table may not exist. The class
 * describes the table with the schema attributes, so
 * {@see SchemaBuilder::registerClass()} and the migration runners create it:
 *
 * ```php
 * $builder->registerClass(DatabaseSessionGenerationStore::class);
 * ```
 *
 * The key is a hash of the user id, so two ids that a collation of the
 * database reads as equal stay two people, and an id of any length fits. An
 * integer and the same number as a string are one person.
 *
 * @api
 */
#[Table(self::TABLE, comment: 'Generation of the sessions of each person')]
#[Column('person_key', 'char', length: 64, notnull: true, comment: 'SHA-256 of the user id')]
#[Column('generation', 'int', length: 10, notnull: true, default: 0)]
#[Key('primary', ['person_key'], name: 'primary')]
final readonly class DatabaseSessionGenerationStore implements SessionGenerationStoreInterface
{
    public const string TABLE = '_middag_session_generations';

    /** How often to try again when another call advanced the same person in between. */
    private const int ATTEMPTS = 100;

    public function __construct(private ConnectionAdapterInterface $connection) {}

    /**
     * @throws MiddagPersistenceException when the number cannot be read, for example without the table
     */
    public function current(int|string $userId): int
    {
        return $this->read($this->key($userId));
    }

    /**
     * It runs in the transaction that is open, if there is one, and opens
     * none: when that transaction is undone, the ending is undone too. A
     * session that keeps the new number is ended then, so end the sessions of
     * the person of the request after the transaction, and not inside it.
     *
     * @throws MiddagPersistenceException when the number cannot be advanced
     */
    public function advance(int|string $userId): int
    {
        $table = $this->table();
        $key = $this->key($userId);

        $this->connection->execute(
            "INSERT INTO {$table} (person_key, generation) VALUES (:person_key, 0)" . $this->connection->dialect()->upsertClause(['person_key'], []),
            ['person_key' => $key],
        );

        $known = $this->read($key);

        // The update names the number it expects, so of two calls at the same
        // time one changes no row, and takes a later number.
        for ($attempt = 0; $attempt < self::ATTEMPTS; ++$attempt) {
            $changed = $this->connection->execute(
                "UPDATE {$table} SET generation = :next WHERE person_key = :person_key AND generation = :known",
                ['next' => $known + 1, 'person_key' => $key, 'known' => $known],
            );

            if (1 === $changed) {
                return $known + 1;
            }

            // The number only grows, so it is above the expected one. Inside a
            // transaction MySQL may still read the old one from its snapshot.
            $known = max($known + 1, $this->read($key));
        }

        throw new MiddagPersistenceException('The generation of the sessions could not be advanced: other calls changed it each time.');
    }

    private function read(string $key): int
    {
        $row = $this->connection->fetch(
            "SELECT generation FROM {$this->table()} WHERE person_key = :person_key",
            ['person_key' => $key],
        );

        return (int) ($row['generation'] ?? 0);
    }

    private function key(int|string $userId): string
    {
        return hash('sha256', (string) $userId);
    }

    private function table(): string
    {
        return $this->connection->dialect()->table(self::TABLE);
    }
}
