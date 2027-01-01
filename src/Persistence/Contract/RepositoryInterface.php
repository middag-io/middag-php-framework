<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence\Contract;

use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Persistence\Repository\AbstractRepository;
use Middag\Framework\Persistence\WriteResult;

/**
 * Generic Data-Mapper repository contract.
 *
 * The Data-Mapper counterpart to the Active Record {@see Model}:
 * domain entities stay persistence-ignorant and the repository loads/stores them through a
 * {@see MapperInterface}. The default {@see AbstractRepository}
 * runs on the same Eloquent-like {@see QueryBuilder} engine, so both
 * persistence styles share one connection seam — pick per need.
 *
 * @api
 *
 * @template T of EntityInterface
 */
interface RepositoryInterface
{
    /**
     * Find a single entity by primary key, or null when absent.
     *
     * @return null|T
     */
    public function find(int $id): ?EntityInterface;

    /**
     * Return every entity in the table.
     *
     * @return list<T>
     */
    public function findAll(): array;

    /**
     * Persist an entity — insert when it has no id, update otherwise.
     *
     * The result counts the rows that this call changed: 1 for a new record,
     * which also has its id in `newId`. 0 means that this call changed nothing,
     * and does not say why: the record may be gone, or the connection counts
     * changed rows (MySQL and MariaDB) and the values were already the same.
     *
     * @param T $entity
     */
    public function save(EntityInterface $entity): WriteResult;

    /**
     * Delete an entity by its primary key. The result counts the rows that this
     * call removed: 0 when the row was not there any more, and also when the
     * entity has no id, because then nothing runs.
     *
     * @param T $entity
     */
    public function delete(EntityInterface $entity): WriteResult;
}
