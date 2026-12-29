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

use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\FieldFactory;

/** One field that a condition shows, and the field that the condition reads. */
final class ConditionForm extends AbstractForm
{
    public function schema(): array
    {
        $condition = World::$condition;

        return [World::$read, FieldFactory::text('shown')->label('Shown')->visibleWhen($condition->field, $condition->operator, $condition->value)];
    }
}
