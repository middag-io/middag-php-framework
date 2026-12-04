<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Validation\Fixture;

use Symfony\Component\Validator\Constraint;

final class Plain extends Constraint
{
    public function validatedBy(): string
    {
        return PlainValidator::class;
    }
}
