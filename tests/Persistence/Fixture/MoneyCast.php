<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Fixture;

use InvalidArgumentException;
use Middag\Framework\Persistence\Contract\CastsAttributes;
use Middag\Framework\Persistence\Model;

/**
 * Single-column cast: integer cents in the DB, {@see Money} in PHP. Null stays null.
 *
 * @internal
 */
final class MoneyCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        return $value === null ? null : new Money((int) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?int
    {
        if ($value === null) {
            return null;
        }

        if (!$value instanceof Money) {
            throw new InvalidArgumentException('MoneyCast expects a Money instance.');
        }

        return $value->cents;
    }
}
