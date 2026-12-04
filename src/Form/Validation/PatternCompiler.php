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
 * contract: the client tests it against the whole value). The server wraps it
 * as `/^(?:<pattern>)$/uD`: anchored at both ends, so the whole value must
 * match, in UTF mode, with `D` so that `$` never matches before a trailing
 * newline (ECMAScript, and the condition evaluator, do not either). A slash in
 * the pattern is escaped, never taken as a delimiter.
 *
 * @internal
 */
final class PatternCompiler
{
    private function __construct() {}

    /**
     * @throws InvalidArgumentException when PCRE cannot compile the pattern
     */
    public static function compile(string $pattern): string
    {
        $escaped = '';
        $length = strlen($pattern);

        for ($i = 0; $i < $length; ++$i) {
            $char = $pattern[$i];

            if ($char === '\\' && $i + 1 < $length) {
                $escaped .= $char . $pattern[++$i];

                continue;
            }

            $escaped .= $char === '/' ? '\/' : $char;
        }

        $compiled = '/^(?:' . $escaped . ')$/uD';

        set_error_handler(static fn (): bool => true);

        try {
            $valid = preg_match($compiled, '') !== false;
        } finally {
            restore_error_handler();
        }

        if (!$valid) {
            throw new InvalidArgumentException(sprintf('Field pattern "%s" is not a valid regular expression.', $pattern));
        }

        return $compiled;
    }
}
