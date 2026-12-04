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

use InvalidArgumentException;
use Middag\Ui\Shared\Enum\FieldType;

/**
 * Date picker field (no time component).
 *
 * @api — obtain instances through the FieldFactory
 */
final class DateField extends AbstractField
{
    /**
     * Minimum selectable date (ISO 8601 string, e.g. '2026-01-01').
     */
    public function minDate(string $value): static
    {
        $this->attributes['min_date'] = $value;

        return $this;
    }

    /**
     * Maximum selectable date (ISO 8601 string).
     */
    public function maxDate(string $value): static
    {
        $this->attributes['max_date'] = $value;

        return $this;
    }

    /**
     * Whether the field value is optional (allows clearing the selection).
     */
    /**
     * Accept only dates a whole number of `$value` steps from `minDate()` (or
     * from 1970-01-01): days for a date field, seconds for a datetime field.
     *
     * Enforced on the server only: the ui wire has no `step` for a date, so
     * it is never sent to the client.
     */
    public function step(int $value): static
    {
        if ($value < 1) {
            throw new InvalidArgumentException('A date step must be at least 1.');
        }

        $this->attributes['step'] = $value;

        return $this;
    }

    public function optional(bool $value = true): static
    {
        $this->attributes['optional'] = $value;

        return $this;
    }

    protected function defaultType(): FieldType
    {
        return FieldType::Date;
    }
}
