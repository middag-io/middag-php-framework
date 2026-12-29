<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Schedule\App\src;

use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;

/** The time of the case, for every worker. */
final class CaseClock implements ClockInterface
{
    /** The second 0 of a case: 2026-01-01. */
    public const int START = 1767225600;

    public static int $now = self::START;

    public function now(): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . self::$now))->setTimezone(new DateTimeZone('UTC'));
    }

    public function sleep(float|int $seconds): void {}

    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return $this;
    }
}
