<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Validation\App\src;

use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\FieldFactory;

/** The title of the schema `contract`, whose limit nobody wrote. */
final class ContractForm extends AbstractForm
{
    public function schema(): array
    {
        return [FieldFactory::text('title')->label('Title')->required()];
    }
}
