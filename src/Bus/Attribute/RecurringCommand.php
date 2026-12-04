<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Attribute;

use Attribute;
use InvalidArgumentException;

/**
 * Declares that a command is dispatched on a schedule (FW-008, Scheduler).
 *
 * Exactly one of `$cron` and `$every` is set. `$every` takes what
 * `RecurringMessage::every()` takes (seconds, an ISO 8601 duration, a relative
 * date string) and `$cron` what `RecurringMessage::cron()` takes. The command is
 * built through its constructor with the named `$arguments`; no service is
 * autowired into it.
 *
 * `RecurringCommandPass` turns each declaration into a `RecurringMessage` in the
 * `Schedule` of `$schedule`, and into an entry of `RecurringCommandCatalog` that
 * a host reads to project the schedule onto its own task system.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class RecurringCommand
{
    /**
     * @param array<string, mixed>     $arguments  named constructor arguments of the command; each value is a scalar, null or a list of those (checked at compile time)
     * @param null|list<string>|string $transports redispatch through these transports
     */
    public function __construct(
        public ?string $cron = null,
        public int|string|null $every = null,
        public ?string $timezone = null,
        public ?string $from = null,
        public ?string $until = null,
        public ?int $jitter = null,
        public array $arguments = [],
        public string $schedule = 'default',
        public array|string|null $transports = null,
    ) {
        if (($cron === null || $cron === '') === ($every === null || $every === '')) {
            throw new InvalidArgumentException('#[RecurringCommand] needs exactly one of "cron" and "every".');
        }

        if ($cron !== null && ($from !== null || $until !== null)) {
            throw new InvalidArgumentException('#[RecurringCommand] "from" and "until" belong to "every", not to "cron".');
        }

        if ($every !== null && $timezone !== null) {
            throw new InvalidArgumentException('#[RecurringCommand] "timezone" belongs to "cron", not to "every".');
        }

        if ($schedule === '') {
            throw new InvalidArgumentException('#[RecurringCommand] "schedule" must not be empty.');
        }

        if ($jitter !== null && $jitter < 0) {
            throw new InvalidArgumentException('#[RecurringCommand] "jitter" must not be negative.');
        }
    }
}
