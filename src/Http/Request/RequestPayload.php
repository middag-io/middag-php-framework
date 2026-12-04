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

use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;

/**
 * The input of an {@see AbstractFormRequest}: the query string and the body
 * merged, the body winning, then trimmed and with `''` turned into `null`.
 *
 * It follows Laravel's request input, with one scope difference: Laravel runs
 * `TrimStrings` and `ConvertEmptyStringsToNull` as global middleware, here they
 * run on this input only, so `#[MapRequestPayload]`, `#[MapQueryString]` and the
 * form engine are not affected (FW-019).
 *
 * - **Merge.** The body wins on a key in both, as in Laravel's
 *   `$this->getInputSource()->all() + $this->query->all()`
 *   (`Illuminate\Http\Request::all()` and `InteractsWithInput`). The keys keep
 *   the query's order first (`array_replace`), where Laravel's `+` lists the body
 *   first: the values are the same. `getPayload()`
 *   is the form body, or the decoded JSON body when the form body is empty.
 *   Uploaded files are not part of it (`$request->files`).
 * - **Trim.** `Illuminate\Foundation\Http\Middleware\TrimStrings`: whitespace and
 *   the invisible characters of `Illuminate\Support\Str::trim()` are removed from
 *   both ends of every string, nested arrays included. A key in the except list
 *   is left alone (Laravel's default `password`, `current_password`,
 *   `password_confirmation`). As in Laravel, a key is matched by its full dotted
 *   path (`user.password`), `*` stands for any characters, and a list index is a
 *   path segment (`tags.0`).
 * - **Empty to null.** `Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull`,
 *   after the trim: a value that is `''` (or only whitespace before the trim)
 *   becomes `null`, nested arrays included. A key left out of the trim is still
 *   converted when it is exactly `''`.
 *
 * A body that is not valid JSON, or that decodes to a scalar, is Symfony's
 * {@see JsonException}, a `RequestExceptionInterface` that the kernel answers
 * with a 400. A body that is empty falls back to the query string.
 *
 * @internal
 */
final class RequestPayload
{
    /** Laravel's `TrimStrings::$except` default. */
    public const array DEFAULT_TRIM_EXCEPT = ['current_password', 'password', 'password_confirmation'];

    /** `Illuminate\Support\Str::INVISIBLE_CHARACTERS`, as a character class body. */
    private const string INVISIBLE_CHARACTERS = '\x{0009}\x{0020}\x{00A0}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180E}\x{2000}-\x{200F}\x{202F}\x{205F}\x{2060}-\x{2064}\x{206A}-\x{206F}\x{3000}\x{2800}\x{3164}\x{FEFF}\x{FFA0}\x{1D159}\x{1D173}-\x{1D17A}';

    /**
     * @param list<string> $trimExcept keys (full dotted path, `*` wildcard) that are never trimmed
     *
     * @return array<string, mixed>
     *
     * @throws JsonException when the body is not a JSON object or array
     */
    public static function extract(Request $request, array $trimExcept = self::DEFAULT_TRIM_EXCEPT): array
    {
        return self::normalize(self::merged($request), $trimExcept, '');
    }

    /**
     * The query string and the body merged, the body winning.
     *
     * @return array<string, mixed>
     *
     * @throws JsonException
     */
    public static function merged(Request $request): array
    {
        return array_replace($request->query->all(), $request->getPayload()->all());
    }

    /**
     * Laravel's `Str::trim()` with no character list: whitespace and invisible
     * characters from both ends. A value that is not valid UTF-8 falls back to
     * PHP's `trim()`, as Laravel does.
     */
    public static function trim(string $value): string
    {
        $class = '\s' . self::INVISIBLE_CHARACTERS;

        return preg_replace('~^[' . $class . ']+|[' . $class . ']+$~u', '', $value) ?? trim($value);
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>            $trimExcept
     *
     * @return array<array-key, mixed>
     */
    private static function normalize(array $data, array $trimExcept, string $prefix): array
    {
        foreach ($data as $key => $value) {
            $path = $prefix . $key;

            if (is_array($value)) {
                $data[$key] = self::normalize($value, $trimExcept, $path . '.');

                continue;
            }

            if (!is_string($value)) {
                continue;
            }

            if (!self::isExcept($path, $trimExcept)) {
                $value = self::trim($value);
            }

            $data[$key] = $value === '' ? null : $value;
        }

        return $data;
    }

    /**
     * @param list<string> $patterns
     */
    private static function isExcept(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern === $path) {
                return true;
            }

            if (str_contains($pattern, '*') && preg_match('/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/u', $path) === 1) {
                return true;
            }
        }

        return false;
    }
}
