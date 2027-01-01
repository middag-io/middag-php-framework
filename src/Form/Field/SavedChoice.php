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

use Middag\Framework\Form\ChoiceContext;

/**
 * What a field of choice says of the record that the form changes.
 *
 * @internal shared by the fields of choice
 */
trait SavedChoice
{
    /**
     * What the record already holds in this field: one value, or each one of a
     * list. The form reads it from the record, never from the request. A null is
     * left out.
     *
     * A value that is here is accepted when it comes back as it was, also when
     * it may not be chosen any more, so the person can change another field and
     * save. Any other value still has to be allowed. A source receives the same
     * values in {@see ChoiceContext::$saved}, so it can give the name of one that
     * is not allowed.
     */
    public function saved(int|string|null ...$values): static
    {
        $this->attributes['saved'] = array_values(array_filter($values, static fn (int|string|null $value): bool => $value !== null));

        return $this;
    }

    /**
     * Refuse what the record holds when it may not be chosen any more: the form
     * is saved only after the person chooses another one, or takes it out of the
     * list. Off unless the field asks.
     */
    public function mustChooseAgain(bool $value = true): static
    {
        $this->attributes['must_choose_again'] = $value;

        return $this;
    }
}
