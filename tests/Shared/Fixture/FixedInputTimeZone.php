<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Shared\Fixture;

use DateTimeZone;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;

/**
 * An input time zone fixed at construction, as a plugin or an adapter binds one.
 */
final readonly class FixedInputTimeZone implements InputTimeZoneProviderInterface
{
    public function __construct(private string $zone) {}

    public function inputTimeZone(): DateTimeZone
    {
        return new DateTimeZone($this->zone);
    }
}
