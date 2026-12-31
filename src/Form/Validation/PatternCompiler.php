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

use InvalidArgumentException;

/**
 * Builds the PCRE pattern the server tests a field `pattern` with.
 *
 * A field pattern travels without delimiters or flags (the `middag-io/ui`
 * contract: the client tests it against the whole value, as the browser does
 * for an HTML `pattern` attribute: `^(?:pattern)$` with the `v` flag). The
 * pattern is read as ECMAScript through {@see EcmaScriptPattern}, the
 * translator the condition evaluator uses, so `\s`, `.`, `[^]`, `\uXXXX` and
 * `\u{...}` mean what they mean in JavaScript. The server then wraps it as
 * `/(*UTF)^(?:<translated>)$/D`: anchored at both ends, so the whole value must
 * match, with `D` so that `$` never matches before a trailing newline
 * (ECMAScript does not either). A slash in the pattern is escaped, never taken
 * as a delimiter.
 *
 * UTF-8 comes from the `(*UTF)` verb, not from the `/u` modifier: `/u` also
 * turns on PCRE2_UCP, which makes `\d`, `\w`, `\s` and `\b` Unicode-aware,
 * while a JavaScript RegExp keeps them ASCII.
 *
 * @internal
 */
final class PatternCompiler
{
    private function __construct() {}

    /**
     * @throws InvalidArgumentException when the pattern is not valid ECMAScript the server can reproduce
     */
    public static function compile(string $pattern): string
    {
        return self::build('Field pattern', $pattern, true, '/(*UTF)^(?:', ')$/D');
    }

    /**
     * The PCRE pattern of a `matches` condition, which looks for it anywhere in the
     * value, as `new RegExp(pattern)` does.
     *
     * @throws InvalidArgumentException when the server cannot read the pattern as the screen does
     */
    public static function compileCondition(mixed $pattern): string
    {
        if (!is_string($pattern)) {
            throw new InvalidArgumentException(sprintf('The value of a "matches" condition is a pattern, and %s was given.', get_debug_type($pattern)));
        }

        return self::build('Condition pattern', $pattern, false, '/(*UTF)', '/D');
    }

    private static function build(string $what, string $pattern, bool $unicode, string $before, string $after): string
    {
        $translated = EcmaScriptPattern::toPcre($pattern, $unicode);

        if ($translated === null) {
            throw new InvalidArgumentException(sprintf('%s "%s" is refused: %s.', $what, $pattern, EcmaScriptPattern::refusal($pattern, $unicode) ?? 'it is not a valid ECMAScript regular expression the server supports'));
        }

        $compiled = $before . $translated . $after;

        $reason = null;
        set_error_handler(static function (int $level, string $message) use (&$reason): bool {
            $reason = $message;

            return true;
        });

        try {
            $valid = preg_match($compiled, '') !== false;
        } finally {
            restore_error_handler();
        }

        if (!$valid) {
            throw new InvalidArgumentException(sprintf('%s "%s" is not a valid regular expression%s.', $what, $pattern, $reason === null ? '' : ': ' . $reason));
        }

        return $compiled;
    }
}
