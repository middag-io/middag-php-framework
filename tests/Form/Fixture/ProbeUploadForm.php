<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form\Fixture;

use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\FieldFactory;

/** @internal */
final class ProbeUploadForm extends AbstractForm
{
    public bool $required = false;

    public int $limit = 3;

    public string $type = '.pdf';

    public function schema(): array
    {
        $field = FieldFactory::file('doc')->maxSize($this->limit)->accept([$this->type]);

        return [$this->required ? $field->required() : $field];
    }
}
