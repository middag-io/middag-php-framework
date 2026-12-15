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
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;

/**
 * Reads a date or date-time from input under the framework's date rule.
 *
 * The rule is ISO 8601 only: `YYYY-MM-DD`, or `YYYY-MM-DDTHH:MM` with
 * optional seconds, an optional fraction of a second and an optional `Z` or
 * `±HH:MM`. Relative text, slashes, a year that is not four digits, impossible
 * dates and numbers are refused (null).
 *
 * - {@see self::parseApiInput()} is the machine-to-machine rule of a request
 *   DTO property without `#[Field]`: a date-time without an offset is refused,
 *   one with an offset is that instant.
 * - {@see self::parseFormInput()} is the rule of a form a person filled in
 *   (the form engine, and a DTO property declared with `#[Field]`): a
 *   date-time without an offset is read in the input time zone.
 *
 * In both, a calendar date (`YYYY-MM-DD`) becomes 00:00 in the input time
 * zone, which comes only from {@see InputTimeZoneProviderInterface} (UTC by
 * default), never from the request.
 *
 * @api
 */
final readonly class IsoDateParser
{
    private InputTimeZoneProviderInterface $timeZones;

    public function __construct(?InputTimeZoneProviderInterface $timeZones = null)
    {
        $this->timeZones = $timeZones ?? new UtcInputTimeZoneProvider();
    }

    /**
     * The instant of a value posted by a request DTO, or null when the value is
     * refused (a date-time without an offset included).
     */
    public function parseApiInput(mixed $value): ?DateTimeImmutable
    {
        $read = IsoDateGrammar::read($value, $this->timeZones->inputTimeZone());

        if ($read === null || ($read['time'] && !$read['offset'])) {
            return null;
        }

        return $read['instant'];
    }

    /**
     * The instant of a value a person typed in a form, or null when the value
     * is refused. Without an offset the value is read in the input time zone.
     */
    public function parseFormInput(mixed $value): ?DateTimeImmutable
    {
        return IsoDateGrammar::read($value, $this->timeZones->inputTimeZone())['instant'] ?? null;
    }
}
