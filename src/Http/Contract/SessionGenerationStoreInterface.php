<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Contract;

/**
 * Keeps one number for each person: the generation of their sessions.
 *
 * A session records the generation it was opened in. To end every session of
 * a person, the number advances, and a session of an earlier generation is no
 * longer accepted. The store is read once in each request, so it answers fast.
 *
 * @api
 */
interface SessionGenerationStoreInterface
{
    /**
     * The generation of the person now. A person the store never saw is in
     * generation 0.
     */
    public function current(int|string $userId): int;

    /**
     * Advance the generation of the person, and answer the new one. Two calls
     * at the same time give two different numbers.
     */
    public function advance(int|string $userId): int;
}
