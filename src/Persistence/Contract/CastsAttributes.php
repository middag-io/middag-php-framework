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

use Middag\Framework\Persistence\Model;

/**
 * A consumer-defined attribute cast (FW-013). Same signature as Laravel's
 * `Illuminate\Contracts\Database\Eloquent\CastsAttributes`.
 *
 * Register it by class name in a model's `$casts`:
 * `protected array $casts = ['price' => MoneyCast::class];`.
 *
 * - Both methods run for every read and every write of the key, including
 *   null, and also when the key is absent from the attributes (value null).
 *   A cast that builds one value out of several columns depends on that.
 * - `$attributes` is the model's attribute array at the time of the call.
 * - {@see set()} runs at assignment. A scalar return becomes the value of
 *   `$key`; an array return is merged into the attributes (several columns).
 * - {@see get()} always receives stored values, never the assigned object.
 *
 * Instances are built once per class through the bound container
 * ({@see Model::setCastResolver()}), or with `new`; keep them stateless.
 *
 * @api
 */
interface CastsAttributes
{
    /**
     * Transform the stored value into its PHP representation.
     *
     * @param array<string, mixed> $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed;

    /**
     * Transform the PHP value into its stored form.
     *
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>|mixed a scalar for the cast's own column, or an array for several columns
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): mixed;
}
