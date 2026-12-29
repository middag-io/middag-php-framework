<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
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
}

namespace Middag\Framework\Http\Client {
    use Middag\Framework\Tests\Cases\Call\CaseTime;

    function microtime(bool $as_float = false): float
    {
        return CaseTime::$microseconds / 1e6;
    }
}
