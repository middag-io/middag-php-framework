<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver\Fixture;

use DateTimeImmutable;
use Middag\Framework\Form\Attribute\Field;
use Middag\Ui\Shared\Enum\FieldType;

/**
 * A parent class that declares a `#[Field]` date property, for a DTO that
 * inherits it: the human date rule must reach the inherited property.
 */
abstract class ParentFieldDateDto
{
    #[Field(type: FieldType::DateTime)]
    public ?DateTimeImmutable $startsAt = null;
}
