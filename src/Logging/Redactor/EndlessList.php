<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging\Redactor;

use ReflectionReference;

/**
 * Ends a list that contains itself, by a reference, where it begins again. Who
 * walks the fields of a log line would never finish, and the process would die
 * for lack of memory.
 *
 * @internal
 */
final class EndlessList
{
    /** What the line shows in the place of the list that begins again. */
    public const string MARKER = '[the same list]';

    private function __construct() {}

    /**
     * @param mixed[] $values
     *
     * @return mixed[] the same values, at any depth, and none of them a reference: what is
     *                 written in the answer does not reach the list of the caller
     */
    public static function end(array $values): array
    {
        return self::copy($values, []);
    }

    /**
     * @param mixed[]             $values
     * @param array<string, true> $open   the references that are being walked, from the outside in
     *
     * @return mixed[]
     */
    private static function copy(array $values, array $open): array
    {
        $copy = [];

        foreach ($values as $key => $value) {
            if (!is_array($value)) {
                $copy[$key] = $value;

                continue;
            }

            $reference = ReflectionReference::fromArrayElement($values, $key)?->getId();
            $copy[$key] = match (true) {
                $reference === null => self::copy($value, $open),
                isset($open[$reference]) => self::MARKER,
                default => self::copy($value, $open + [$reference => true]),
            };
        }

        return $copy;
    }
}
