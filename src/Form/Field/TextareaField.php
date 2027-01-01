<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Field;

use Middag\Ui\Shared\Enum\FieldType;

/**
 * Multi-line text area field.
 *
 * @api — obtain instances through the FieldFactory
 */
final class TextareaField extends AbstractField
{
    /**
     * The most characters the text may have. Without it the limit is 10,000, so a
     * field that needs more says its own.
     */
    public function max(int $value): static
    {
        $this->attributes['max'] = $value;

        return $this;
    }

    public function min(int $value): static
    {
        $this->attributes['min'] = $value;

        return $this;
    }

    public function rows(int $value): static
    {
        $this->attributes['rows'] = $value;

        return $this;
    }

    public function cols(int $value): static
    {
        $this->attributes['cols'] = $value;

        return $this;
    }

    protected function defaultType(): FieldType
    {
        return FieldType::Textarea;
    }
}
