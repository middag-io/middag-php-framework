<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Field;

use InvalidArgumentException;
use Middag\Framework\Form\Validation\PatternCompiler;
use Middag\Ui\Shared\Enum\FieldType;

/**
 * Single-line text input field.
 *
 * @api — obtain instances through the FieldFactory
 */
final class TextField extends AbstractField
{
    /**
     * The most characters the text may have. Without it the limit is 10,000, so a
     * field that needs more says its own.
     */
    public function max(int $value): static
    {
        $this->attributes['max'] = $value;

        return $this;
    }

    public function min(int $value): static
    {
        $this->attributes['min'] = $value;

        return $this;
    }

    /**
     * The HTML `pattern` the whole value must match, read as ECMAScript as the
     * browser reads it. A pattern the server cannot read the same way is
     * refused here, when the field is defined, not on the first request, and
     * the exception message names the construct that failed.
     *
     * The server anchors it as `/(*UTF)^(?:pattern)$/D` and refuses:
     * PCRE-only syntax (inline flags and any `(?` group other than `(?:`,
     * `(?=`, `(?!`, `(?<=`, `(?<!`, `(?<name>`; `(*VERB)`; possessive
     * quantifiers; `\A`, `\z`, `\Q`, `\E` and other non-ECMAScript letter or digit
     * escapes); a legacy octal escape, `\c` without a letter, `\x` without two
     * hex digits, `\u` without four hex digits, a lone surrogate, a code point
     * past `U+10FFFF`; a Unicode property PCRE does not define alike; an
     * unmatched `)`, an unclosed `(` or `[`; a quantifier on nothing, on a
     * quantifier, an assertion or a lookaround; a `{` that is not a quantifier;
     * an unescaped `}` or `]`; an identity escape of a non-syntax character; in
     * a class, an unescaped `( ) [ ] { } / | -`, a doubled punctuator, a range
     * end that is not a single character, `\B` and class-set syntax (nested
     * classes, `&&`, `--`, `\q{}`); and a back reference to a group that does
     * not exist, inside a class, or to a group inside a repeated group such
     * as `(a)*\1`.
     *
     * @throws InvalidArgumentException
     */
    public function pattern(string $value): static
    {
        PatternCompiler::compile($value);
        $this->attributes['pattern'] = $value;

        return $this;
    }

    protected function defaultType(): FieldType
    {
        return FieldType::Text;
    }
}
