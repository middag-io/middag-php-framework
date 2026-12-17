<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Shared\Date;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The one grammar of a date or date-time the framework reads from input, shared
 * by the form engine and the request DTO mapping so both read the same instant.
 *
 * Accepted: `YYYY-MM-DD`, and `YYYY-MM-DDTHH:MM` with optional `:SS`, an
 * optional fraction after the seconds (up to nine digits, kept to the
 * microsecond) and an optional offset, `Z` or `±HH:MM`. The `T` and the `Z` are
 * upper case. Everything else is refused: relative text (`tomorrow`,
 * `+1 day`), slashes (`11/12/2026`), a year that is not four digits, a
 * calendar date that does not exist (`2026-02-30`), an hour past 23, a minute
 * or a second past 59, an offset on a calendar date, and a number.
 *
 * A value with an offset is that instant. A value without one is read in
 * `$zone`; a calendar date becomes 00:00 there.
 *
 * A date-time without an offset whose wall-clock time does not exist in
 * `$zone`, because a daylight saving change skips it (`2026-03-08T02:30` in
 * `America/New_York`), is refused rather than moved forward. A calendar date
 * is never refused for that: where 00:00 is skipped (a zone whose change
 * happens at midnight), it becomes the first instant of that day. A wall-clock
 * time that happens twice (the hour repeated when daylight saving ends) is
 * the first of the two.
 *
 * @internal
 */
final class IsoDateGrammar
{
    private const string PATTERN = '/^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,9}))?)?(Z|[+-]\d{2}:\d{2})?)?$/D';

    private function __construct() {}

    /**
     * @return null|array{instant: DateTimeImmutable, time: bool, offset: bool} null when the value is refused
     */
    public static function read(mixed $value, DateTimeZone $zone): ?array
    {
        if (!is_string($value) || preg_match(self::PATTERN, $value, $match) !== 1) {
            return null;
        }

        [$year, $month, $day] = [(int) $match[1], (int) $match[2], (int) $match[3]];

        if (!checkdate($month, $day, $year)) {
            return null;
        }

        $time = isset($match[4]) && $match[4] !== '';
        $hour = $time ? (int) $match[4] : 0;
        // The pattern captures the minutes with the hours, never alone.
        $minute = $time ? (int) ($match[5] ?? 0) : 0;
        $second = isset($match[6]) && $match[6] !== '' ? (int) $match[6] : 0;

        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        $offset = $match[8] ?? '';

        if ($offset !== '' && $offset !== 'Z' && ((int) substr($offset, 1, 2) > 23 || (int) substr($offset, 4, 2) > 59)) {
            return null;
        }

        $fraction = str_pad(substr($match[7] ?? '', 0, 6), 6, '0');
        $readZone = match ($offset) {
            '' => $zone,
            'Z' => new DateTimeZone('UTC'),
            default => new DateTimeZone($offset),
        };

        $wallClock = sprintf('%04d-%02d-%02d %02d:%02d:%02d.%s', $year, $month, $day, $hour, $minute, $second, $fraction);
        $instant = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $wallClock, $readZone);

        if (!$instant instanceof DateTimeImmutable) {
            return null;
        }

        // PHP moves a wall-clock time skipped by a daylight saving change
        // forward instead of failing: refuse a time that did not exist.
        if ($time && $offset === '' && $instant->format('Y-m-d H:i:s.u') !== $wallClock) {
            return null;
        }

        return ['instant' => $instant, 'time' => $time, 'offset' => $offset !== ''];
    }
}
