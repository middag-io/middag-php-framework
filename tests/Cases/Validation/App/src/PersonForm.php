<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Validation\App\src;

use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\FieldFactory;

/**
 * The schema `person` of the cases, as the form of a page. No case sends `active`
 * in a form, and a box that nobody ticked is a "no",
 * so it is not here.
 */
final class PersonForm extends AbstractForm
{
    public function schema(): array
    {
        return [
            FieldFactory::text('name')->label('Name')->required()->max(10),
            FieldFactory::integer('age')->label('Age')->min(0)->max(150),
            FieldFactory::date('born')->label('Born'),
            FieldFactory::select('role')->label('Role')->options(['student' => 'Student', 'teacher' => 'Teacher']),
            FieldFactory::password('password')->label('Password')->max(4096),
        ];
    }
}
