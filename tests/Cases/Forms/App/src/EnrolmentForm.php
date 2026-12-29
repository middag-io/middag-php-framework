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
use Middag\Ui\Shared\Enum\ConditionOperator;

/** The form `enrolment` of the cases. */
final class EnrolmentForm extends AbstractForm
{
    public function schema(): array
    {
        return [
            FieldFactory::select('kind')->label('Kind')->options(['person' => 'Person', 'company' => 'Company'])->required(),
            FieldFactory::text('name')->label('Name')->required(),
            FieldFactory::text('company_name')->label('Company name')->required()->visibleWhen('kind', ConditionOperator::Eq, 'company'),
            FieldFactory::integer('age')->label('Age'),
            FieldFactory::text('guardian')->label('Guardian')->requiredWhen('age', ConditionOperator::Lt, 18),
            FieldFactory::entityPicker('course')->label('Course')->source('courses')->scope(['customer' => World::$customer]),
            FieldFactory::checkbox('accepts')->label('Accepts'),
            FieldFactory::text('code')->label('Code')->readonly(),
            FieldFactory::password('password')->label('Password'),
        ];
    }

    protected function clearsHiddenFields(): bool
    {
        return true;
    }
}
