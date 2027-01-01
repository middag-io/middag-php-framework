<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The transport of Symfony asks PHP for the time, and not a clock.

namespace Symfony\Component\Messenger\Bridge\Doctrine\Transport;

use Middag\Framework\Tests\Cases\Queue\App\src\CaseClock;

function microtime(bool $as_float = false): float
{
    return (float) CaseClock::$now;
}
