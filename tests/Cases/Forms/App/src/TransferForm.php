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
use Middag\Framework\Form\FieldFactory;

/** The form `transfer` of the cases, which refuses a field that it does not have. */
final class TransferForm extends AbstractForm
{
    public function schema(): array
    {
        return [FieldFactory::text('to')->label('To')->required()];
    }

    protected function refusesUnknownFields(): bool
    {
        return true;
    }
}
