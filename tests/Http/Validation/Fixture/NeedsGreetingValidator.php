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
use Symfony\Component\Validator\ConstraintValidator;

final class NeedsGreetingValidator extends ConstraintValidator
{
    public function __construct(private readonly string $greeting) {}

    public function validate(mixed $value, Constraint $constraint): void
    {
        if ($value !== $this->greeting) {
            $this->context->buildViolation('expected ' . $this->greeting)->addViolation();
        }
    }
}
