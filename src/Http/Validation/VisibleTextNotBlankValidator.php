<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Validation;

use Middag\Framework\Http\Request\RequestPayload;
use Middag\Framework\Http\Request\StringTrimmer;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotBlankValidator;

/**
 * Symfony's `NotBlank`, which on a property of an object also refuses a text
 * made only of spaces: a required name typed as three spaces is missing, as it
 * already is in a form and in a form request, which trim it. The text itself is
 * not changed.
 *
 * A password keeps its spaces, by the names that a form request does not trim. A
 * constraint with a `normalizer` of its own is left to it, and so is a value
 * validated alone, outside an object.
 *
 * @internal
 */
final class VisibleTextNotBlankValidator extends NotBlankValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (is_string($value) && $constraint instanceof NotBlank && $constraint->normalizer === null && $this->isTrimmed($this->context->getPropertyName())) {
            $value = StringTrimmer::trim($value);
        }

        parent::validate($value, $constraint);
    }

    private function isTrimmed(?string $property): bool
    {
        if ($property === null) {
            return false;
        }

        $name = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $property));

        return !in_array($name, RequestPayload::DEFAULT_TRIM_EXCEPT, true);
    }
}
