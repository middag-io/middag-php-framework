<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The random part of a wait is the one that the case draws.

namespace Middag\Framework\Bus\Worker;

use Middag\Framework\Tests\Cases\Line\Draw;

function random_int(int $min, int $max): int
{
    return Draw::$percent === null ? \random_int($min, $max) : $min + intdiv(($max - $min) * Draw::$percent, 100);
}
