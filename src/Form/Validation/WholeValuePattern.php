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

use Symfony\Component\Validator\Constraints\Regex;

/**
 * A `Regex` over a {@see PatternCompiler} pattern. Its validator refuses a value
 * that is not valid UTF-8 first, because `(*UTF)` without the `/u` modifier
 * leaves PHP skipping the UTF-8 check of the subject.
 *
 * @internal
 */
final class WholeValuePattern extends Regex
{
    public function validatedBy(): string
    {
        return WholeValuePatternValidator::class;
    }
}
