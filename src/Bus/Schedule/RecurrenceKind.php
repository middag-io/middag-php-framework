<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Schedule;

/**
 * How a {@see RecurringCommandDeclaration} recurs: by a cron expression or by a
 * fixed frequency.
 *
 * @api
 */
enum RecurrenceKind: string
{
    case Cron = 'cron';

    case Frequency = 'frequency';
}
