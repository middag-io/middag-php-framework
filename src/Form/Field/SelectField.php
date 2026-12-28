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

use Closure;
use Middag\Ui\Shared\Enum\FieldType;

/**
 * Single-value select dropdown field.
 *
 * @api — obtain instances through the FieldFactory
 */
final class SelectField extends AbstractField
{
    use SavedChoice;

    /**
     * Set static options as key => label pairs.
     *
     * @param array<int|string, string> $items
     */
    public function options(array $items): static
    {
        $this->options = $items;

        return $this;
    }

    /**
     * Defer option loading to a Closure. It runs when the field is rendered, and
     * again when the form is validated: a value outside what it gives is refused.
     */
    public function optionsFrom(Closure $loader): static
    {
        $this->attributes['options_loader'] = $loader;

        return $this;
    }

    public function searchable(bool $value = true): static
    {
        $this->attributes['searchable'] = $value;

        return $this;
    }

    /**
     * The most items the list may have. Without it the limit is 1,000.
     */
    public function maxItems(int $value): static
    {
        $this->attributes['max_items'] = $value;

        return $this;
    }

    protected function defaultType(): FieldType
    {
        return FieldType::Select;
    }
}
