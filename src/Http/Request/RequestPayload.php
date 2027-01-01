<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Request;

use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

/**
 * The input of an {@see AbstractFormRequest}: the query string and the body
 * merged, the body winning, then trimmed and with `''` turned into `null`.
 *
 * It follows Laravel's request input, with one scope difference: Laravel runs
 * `TrimStrings` and `ConvertEmptyStringsToNull` as global middleware, here they
 * run on this input only, so `#[MapRequestPayload]` and `#[MapQueryString]` are
 * not affected (FW-019). The form engine does not read this input: it normalizes
 * its own payload (`InputNormalizer`, trimming with {@see StringTrimmer} too).
 *
 * - **Merge.** The body wins on a key in both, as in Laravel's
 *   `$this->getInputSource()->all() + $this->query->all()`
 *   (`Illuminate\Http\Request::all()` and `InteractsWithInput`), so the body's
 *   keys come first, then the query-only ones. `getPayload()`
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
 * with a 400. When it says that it is neither a form nor JSON, such as XML, it is
 * a 415. A body that is empty falls back to the query string.
 *
 * The public surface is {@see self::extract()} and {@see self::DEFAULT_TRIM_EXCEPT}:
 * a host adapter's own argument resolver reads the input the same way an
 * {@see AbstractFormRequest} does. {@see self::merged()} and {@see self::trim()}
 * stay `@internal`.
 *
 * @api
 */
final class RequestPayload
{
    /** Laravel's `TrimStrings::$except` default. */
    public const array DEFAULT_TRIM_EXCEPT = ['current_password', 'password', 'password_confirmation'];

    /**
     * @param list<string> $trimExcept keys (full dotted path, `*` wildcard) that are never trimmed
     *
     * @return array<string, mixed>
     *
     * @throws JsonException                     when the body is not a JSON object or array
     * @throws UnsupportedMediaTypeHttpException when the body says that it is something else, such as XML
     */
    public static function extract(Request $request, array $trimExcept = self::DEFAULT_TRIM_EXCEPT): array
    {
        return self::normalize(self::merged($request), $trimExcept, '');
    }

    /**
     * The query string and the body merged, the body winning.
     *
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws JsonException
     * @throws UnsupportedMediaTypeHttpException
     */
    public static function merged(Request $request): array
    {
        return self::body($request) + $request->query->all();
    }

    /**
     * The body alone, as it came. Every way of reading a body here goes through this
     * one, so they give the same answer to a body that they cannot read.
     *
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws JsonException                     when a form, a JSON, or a body that does not say what it is cannot be read
     * @throws UnsupportedMediaTypeHttpException when the body says that it is something else, such as XML
     */
    public static function body(Request $request): array
    {
        try {
            return $request->getPayload()->all();
        } catch (JsonException $jsonException) {
            $type = (string) $request->headers->get('Content-Type');

            if ($type === '' || stripos($type, 'json') !== false || $request->getContentTypeFormat() === 'form') {
                throw $jsonException;
            }

            throw new UnsupportedMediaTypeHttpException('The body is neither a form nor JSON.', $jsonException);
        }
    }

    /**
     * Laravel's `Str::trim()` with no character list ({@see StringTrimmer}).
     *
     * @internal
     */
    public static function trim(string $value): string
    {
        return StringTrimmer::trim($value);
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

            if (str_contains($pattern, '*') && preg_match('#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '\z#su', $path) === 1) {
                return true;
            }
        }

        return false;
    }
}
