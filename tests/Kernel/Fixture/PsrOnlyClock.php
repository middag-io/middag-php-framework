<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Fixture;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * A clock of a product: it has only the PSR contract, and it stands still.
 *
 * @internal
 */
final class PsrOnlyClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-01-15 10:00:00 UTC');
    }
}
