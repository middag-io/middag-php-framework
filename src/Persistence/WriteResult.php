<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence;

use InvalidArgumentException;

/**
 * What a write did: how many rows this call changed, and the id of the record
 * that was just created.
 *
 * `$changed` is 0 when nothing was written: the record was not there any more,
 * or a condition of the write did not hold. A caller that tells a person
 * "saved" or "deleted" reads it first.
 *
 * @api
 */
final readonly class WriteResult
{
    /**
     * @param int      $changed rows that this call changed
     * @param null|int $newId   the id of the record that this call created; null when it created none
     */
    public function __construct(
        public int $changed,
        public ?int $newId = null,
    ) {
        if ($changed < 0) {
            throw new InvalidArgumentException('A write result cannot count fewer than 0 rows.');
        }
    }

    /**
     * Whether this call changed at least one row.
     */
    public function changedAny(): bool
    {
        return $this->changed > 0;
    }
}
