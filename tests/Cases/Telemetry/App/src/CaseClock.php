<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Telemetry\App\src;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/** The time of the case. */
final class CaseClock implements ClockInterface
{
    public static int $now = 0;

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . self::$now);
    }
}
