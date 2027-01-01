<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Shared\Date;

use DateTimeImmutable;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Psr\Clock\ClockInterface;

/**
 * The current instant, in the time zone of the input.
 *
 * Symfony's resolver of a date argument reads a value without an offset in the
 * zone of its clock, so this clock is how the bound
 * {@see InputTimeZoneProviderInterface} reaches the dates of an address.
 *
 * @internal
 */
final readonly class InputZoneClock implements ClockInterface
{
    public function __construct(
        private ?ClockInterface $clock = null,
        private ?InputTimeZoneProviderInterface $timeZones = null,
    ) {}

    public function now(): DateTimeImmutable
    {
        $now = $this->clock?->now() ?? new DateTimeImmutable();

        return $now->setTimezone(($this->timeZones ?? new UtcInputTimeZoneProvider())->inputTimeZone());
    }
}
