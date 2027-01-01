<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Forms\App\src;

use Middag\Framework\Form\AbstractForm;

/** One field that a condition shows, and the field that the condition reads. */
final class ConditionForm extends AbstractForm
{
    public function schema(): array
    {
        // The condition is given ready: `visibleWhen()` refuses a pattern that cannot be
        // read, and the case asks what a condition with one answers.
        return [World::$read, new ConditionedField('shown', World::$condition)];
    }
}
