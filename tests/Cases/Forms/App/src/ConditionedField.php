<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Forms\App\src;

use Middag\Ui\Condition\Condition;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Form\FieldConstraints;
use Middag\Ui\Form\FieldDefinition;
use Middag\Ui\Shared\Enum\FieldType;

/** A text with a condition that nobody checked. */
final readonly class ConditionedField implements FieldInterface
{
    public function __construct(private string $name, private Condition $condition) {}

    public function name(): string
    {
        return $this->name;
    }

    public function toDefinition(): FieldDefinition
    {
        return new FieldDefinition($this->name, FieldType::Text, 'Shown', null, null, new FieldConstraints(), [], [$this->condition], []);
    }
}
