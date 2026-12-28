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

use BackedEnum;
use InvalidArgumentException;
use Middag\Ui\Shared\Enum\FieldType;

/**
 * Generic field for FieldType variants without type-specific behavior
 * (checkbox, switch, hidden, etc.).
 *
 * Requires explicit FieldType because no default exists.
 *
 * @api — obtain instances through the FieldFactory
 */
final class GenericField extends AbstractField
{
    public function __construct(string $name, FieldType $type)
    {
        parent::__construct($name, $type);
    }

    /**
     * Take the cases of a backed enum as the list of the field: the value of each
     * case is what is sent, and its name is what is shown. The rules of the field
     * then see the case, as they do on the object.
     *
     * @internal called by the reader of a DTO
     *
     * @param class-string<BackedEnum> $enum
     */
    public function casesOf(string $enum): static
    {
        $this->options = array_column($enum::cases(), 'name', 'value');
        $this->attributes['enum'] = $enum;

        return $this;
    }

    /**
     * Say that the field has a list which only the object can read, so the form
     * leaves the check to the object in place of refusing every value.
     *
     * @internal called by the reader of a DTO
     */
    public function choiceOfTheObject(): static
    {
        $this->attributes['choice_of_the_object'] = true;

        return $this;
    }

    protected function defaultType(): FieldType
    {
        throw new InvalidArgumentException('GenericField requires explicit FieldType via constructor.');
    }
}
