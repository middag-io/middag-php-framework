<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture;

use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\FieldFactory;
use Middag\Ui\Form\Group;

/**
 * Form fixture for the submission path through the kernel: a required text,
 * a select with static options, a grouped multiselect and a display field.
 *
 * @internal
 */
final class TicketForm extends AbstractForm
{
    public function schema(): array
    {
        return [
            FieldFactory::header('intro'),
            FieldFactory::text('title')->required()->max(50),
            FieldFactory::select('status')->options(['open' => 'Open', 'closed' => 'Closed']),
            Group::of('extra')->fields(FieldFactory::multiselect('tags')->options(['bug' => 'Bug', 'ui' => 'UI'])),
        ];
    }
}
