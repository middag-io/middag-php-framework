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
 * A cast with no column of its own: it reads `amount` and `currency` and writes
 * both (an array return). It records every call so a test can see that it runs
 * for null and for an absent key.
 *
 * @internal
 */
final class CurrencyMoneyCast implements CastsAttributes
{
    /** @var list<array{method: string, key: string, value: mixed}> */
    public static array $calls = [];

    public function get(Model $model, string $key, mixed $value, array $attributes): ?CurrencyMoney
    {
        self::$calls[] = ['method' => 'get', 'key' => $key, 'value' => $value];

        if (!isset($attributes['amount'], $attributes['currency'])) {
            return null;
        }

        return new CurrencyMoney((int) $attributes['amount'], (string) $attributes['currency']);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        self::$calls[] = ['method' => 'set', 'key' => $key, 'value' => $value];

        if ($value === null) {
            return ['amount' => null, 'currency' => null];
        }

        if (!$value instanceof CurrencyMoney) {
            throw new InvalidArgumentException('CurrencyMoneyCast expects a CurrencyMoney.');
        }

        return ['amount' => $value->amount, 'currency' => $value->currency];
    }
}
