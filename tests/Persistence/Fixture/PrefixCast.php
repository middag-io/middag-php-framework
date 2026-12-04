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

use Middag\Framework\Persistence\Contract\CastsAttributes;
use Middag\Framework\Persistence\Model;

/**
 * A cast with a required constructor argument: only a container can build it.
 *
 * @internal
 */
final readonly class PrefixCast implements CastsAttributes
{
    public function __construct(private string $prefix) {}

    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : $this->prefix . $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return str_starts_with((string) $value, $this->prefix)
            ? substr((string) $value, strlen($this->prefix))
            : (string) $value;
    }
}
