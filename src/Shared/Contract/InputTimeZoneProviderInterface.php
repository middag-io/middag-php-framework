<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Shared\Contract;

use DateTimeZone;

/**
 * The time zone in which a date-time typed by a person, without an offset, is
 * read, and in which a calendar date (`YYYY-MM-DD`) becomes an instant.
 *
 * This is the single configuration point of the date input rule: the plugin,
 * application or component binds it (the Moodle adapter offers the user's
 * time zone, the WordPress adapter the site time zone), and the default is
 * UTC. The client never chooses it through the request: nothing reads a time
 * zone from a header, a query parameter or the body. The library has no
 * global setting besides this binding.
 *
 * Everything here that reads a typed date asks it: the fields of a form, the
 * dates of a DTO, also with a declared format, the date of an address that a
 * controller receives, and `IsoDateParser`. A value that carries its own offset
 * keeps it.
 *
 * It is asked on every read, so an implementation may answer per request
 * (per user).
 *
 * @api
 */
interface InputTimeZoneProviderInterface
{
    public function inputTimeZone(): DateTimeZone;
}
