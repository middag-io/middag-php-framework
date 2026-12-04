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
use Middag\Framework\Form\Validation\PatternCompiler;
use Middag\Ui\Shared\Enum\FieldType;

/**
 * Single-line text input field.
 *
 * @api — obtain instances through the FieldFactory
 */
final class TextField extends AbstractField
{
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

    /**
     * The HTML `pattern` the whole value must match, read as ECMAScript as the
     * browser reads it. A pattern the server cannot read the same way is
     * refused here, when the field is defined, not on the first request.
     *
     * @throws InvalidArgumentException
     */
    public function pattern(string $value): static
    {
        PatternCompiler::compile($value);
        $this->attributes['pattern'] = $value;

        return $this;
    }

    protected function defaultType(): FieldType
    {
        return FieldType::Text;
    }
}
