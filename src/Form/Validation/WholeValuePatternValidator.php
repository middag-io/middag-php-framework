<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Validation;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Constraints\RegexValidator;

/**
 * @internal
 */
final class WholeValuePatternValidator extends RegexValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if ($constraint instanceof Regex && is_string($value) && $value !== '' && !mb_check_encoding($value, 'UTF-8')) {
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ value }}', '"' . mb_scrub($value) . '"')
                // A Regex built without a pattern never reaches a validator.
                ->setParameter('{{ pattern }}', $constraint->pattern ?? '')
                ->setCode(Regex::REGEX_FAILED_ERROR)
                ->addViolation();

            return;
        }

        parent::validate($value, $constraint);
    }
}
