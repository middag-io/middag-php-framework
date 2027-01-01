<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Language\App\src;

use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\FieldFactory;

/** One field, whose label is the text of the step. */
final class LabelForm extends AbstractForm
{
    public static string $key = '';

    public function schema(): array
    {
        return [FieldFactory::text('field')->label(self::$key, 'messages')];
    }
}
