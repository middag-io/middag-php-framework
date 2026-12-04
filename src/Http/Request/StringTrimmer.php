<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Request;

/**
 * Laravel's `Illuminate\Support\Str::trim()` with no character list, the
 * trim of `TrimStrings`: whitespace, the invisible characters
 * (`Str::INVISIBLE_CHARACTERS`) and `" \n\r\t\v\0"` are removed from both
 * ends. A value that is not valid UTF-8 falls back to PHP's `trim()`.
 *
 * The trailing match may only begin at the first character of a run (the
 * negative lookbehind) and consumes the rest possessively, which keeps the
 * expression linear on a long run of whitespace followed by anything else.
 *
 * Shared by the request input ({@see RequestPayload}) and the form engine
 * (`InputNormalizer`) so both trim the same way.
 *
 * @internal
 */
final class StringTrimmer
{
    /** `Illuminate\Support\Str::INVISIBLE_CHARACTERS`, as a character class body. */
    private const string INVISIBLE_CHARACTERS = '\x{0009}\x{0020}\x{00A0}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180E}\x{2000}\x{2001}\x{2002}\x{2003}\x{2004}\x{2005}\x{2006}\x{2007}\x{2008}\x{2009}\x{200A}\x{200B}\x{200C}\x{200D}\x{200E}\x{200F}\x{202F}\x{205F}\x{2060}\x{2061}\x{2062}\x{2063}\x{2064}\x{2065}\x{206A}\x{206B}\x{206C}\x{206D}\x{206E}\x{206F}\x{3000}\x{2800}\x{3164}\x{FEFF}\x{FFA0}\x{1D159}\x{1D173}\x{1D174}\x{1D175}\x{1D176}\x{1D177}\x{1D178}\x{1D179}\x{1D17A}\x{E0020}';

    public static function trim(string $value): string
    {
        $whitespace = '[\s' . self::INVISIBLE_CHARACTERS . " \n\r\t\v\0" . ']';

        return preg_replace('~^' . $whitespace . '+|' . $whitespace . '(?<!' . $whitespace . $whitespace . ')' . $whitespace . '*+$~u', '', $value) ?? trim($value);
    }
}
