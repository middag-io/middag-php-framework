<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Field;

use Middag\Ui\Shared\Enum\FieldType;

/**
 * Duration picker field — seconds-based, host-agnostic.
 *
 * @api — obtain instances through the FieldFactory
 */
final class DurationField extends AbstractField
{
    /**
     * Unit sizes in seconds the client offers, e.g. `[60, 3600, 86400]`.
     *
     * The Inertia renderer sends them as `props.units`: integers greater than
     * zero, without repeats; an empty list is not sent.
     *
     * @param array<int, int> $units unit sizes in seconds (e.g. 60 = minutes, 3600 = hours)
     */
    public function units(array $units): static
    {
        $this->attributes['units'] = $units;

        return $this;
    }

    /**
     * Unit size in seconds selected for an empty value; must be one of `units()`
     * when both are set.
     *
     * The Inertia renderer sends it as `props.defaultUnit` when it is greater
     * than zero.
     */
    public function defaultUnit(int $unit): static
    {
        $this->attributes['default_unit'] = $unit;

        return $this;
    }

    protected function defaultType(): FieldType
    {
        return FieldType::Duration;
    }
}
