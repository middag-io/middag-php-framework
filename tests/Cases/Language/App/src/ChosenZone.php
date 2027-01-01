<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Language\App\src;

use DateTimeZone;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;

/** The zone that the application chooses, when it chooses one. */
final class ChosenZone implements InputTimeZoneProviderInterface
{
    public static ?string $name = null;

    public function inputTimeZone(): DateTimeZone
    {
        return new DateTimeZone((string) self::$name);
    }
}
