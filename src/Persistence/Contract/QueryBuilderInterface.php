<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence\Contract;

/**
 * Marker interface for the Query Builder.
 *
 * Lets callers type-hint the builder without depending on the concrete
 * implementation. Implementations are mutable, as
 * Illuminate\Database\Query\Builder is: a fluent method changes the receiver
 * and returns it. Branch a shared builder with {@see self::clone()}.
 *
 * @api
 */
interface QueryBuilderInterface
{
    /**
     * A copy that no later call on either builder can affect (`clone $this`).
     */
    public function clone(): static;
}
