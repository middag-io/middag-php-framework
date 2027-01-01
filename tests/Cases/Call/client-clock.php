<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The time of the case, for the client of Symfony and for the one of the library: both ask PHP for it.

namespace Symfony\Component\HttpClient\Response {
    use Middag\Framework\Tests\Cases\Call\CaseTime;

    function microtime(bool $as_float = false): float
    {
        return CaseTime::$microseconds / 1e6;
    }

    function hrtime(bool $as_number = false): int
    {
        return CaseTime::$microseconds * 1000;
    }

    function usleep(int $microseconds): void
    {
        CaseTime::$microseconds += $microseconds;
    }

    // The one that Symfony waits with since 7.4.28 and 8.2.3; the older ones use usleep().
    function time_nanosleep(int $seconds, int $nanoseconds): bool
    {
        CaseTime::$microseconds += $seconds * 1_000_000 + intdiv($nanoseconds, 1000);

        return true;
    }
}

namespace Middag\Framework\Http\Client {
    use Middag\Framework\Tests\Cases\Call\CaseTime;

    function microtime(bool $as_float = false): float
    {
        return CaseTime::$microseconds / 1e6;
    }
}
