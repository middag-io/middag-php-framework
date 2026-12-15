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

use DateTimeZone;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;

/**
 * The default input time zone: UTC.
 *
 * @api
 */
final readonly class UtcInputTimeZoneProvider implements InputTimeZoneProviderInterface
{
    public function inputTimeZone(): DateTimeZone
    {
        return new DateTimeZone('UTC');
    }
}
