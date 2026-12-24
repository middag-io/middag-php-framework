<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging;

use Closure;
use Stringable;
use Throwable;

/**
 * The place of a value that throws while it is written to a log: a
 * `JsonSerializable` or a `__toString()` that fails must not cost the line, nor
 * reach whoever was logging.
 *
 * A writer uses it only after a write has failed, so a value that can be
 * written is read once and is never changed.
 *
 * @internal
 */
final class UnreadableValue
{
    /** What the line shows in the place of the value. It never carries the text of the failure. */
    public const string MARKER = '[unreadable]';

    private function __construct() {}

    /**
     * @param mixed[] $values
     *
     * @return mixed[] the same values, at any depth, with the marker in the place of each object that throws
     */
    public static function replaceIn(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = self::replaceIn($value);
            } elseif (is_object($value) && !self::isReadable($value)) {
                $values[$key] = self::MARKER;
            }
        }

        return $values;
    }

    public static function text(string|Stringable $text): string
    {
        try {
            return (string) $text;
        } catch (Throwable) {
            return self::MARKER;
        }
    }

    /**
     * Whether both ways a writer reads an object work. JSON also reads what the
     * object holds.
     */
    private static function isReadable(object $value): bool
    {
        return self::succeeds(static fn (): false|string => json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR))
            && (!$value instanceof Stringable || self::succeeds($value->__toString(...)));
    }

    private static function succeeds(Closure $read): bool
    {
        try {
            $read();

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
