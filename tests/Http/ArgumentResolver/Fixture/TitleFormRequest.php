<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver\Fixture;

use Middag\Framework\Http\Request\AbstractFormRequest;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A real form request service: one required field.
 */
final class TitleFormRequest extends AbstractFormRequest
{
    public function rules(): array
    {
        return ['title' => new Assert\NotBlank()];
    }
}
