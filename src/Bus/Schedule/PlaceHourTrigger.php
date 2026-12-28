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

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;
use Middag\Framework\Bus\Attribute\RecurringCommand;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Trigger\AbstractDecoratedTrigger;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

/**
 * The hour of a place, on the two days of the year when its clock changes: an
 * hour that does not exist runs at the change, and an hour that comes twice
 * runs once, the first time. Symfony's cron trigger runs the first at an hour
 * that nobody asked for and the second twice.
 *
 * An expression with no hour of its own (`*` or a step of it) is an interval:
 * it runs in every hour that passes, and this trigger leaves it alone.
 *
 * @internal built from {@see RecurringCommand}
 */
final class PlaceHourTrigger extends AbstractDecoratedTrigger
{
    private readonly DateTimeZone $zone;

    public function __construct(private readonly TriggerInterface $trigger, string $timezone)
    {
        parent::__construct($trigger);

        $this->zone = new DateTimeZone($timezone);
    }

    public function __toString(): string
    {
        return (string) $this->trigger;
    }

    /**
     * The factory of the message of a cron declaration that has a zone.
     */
    public static function cron(string $expression, object $message, string $timezone): RecurringMessage
    {
        $recurring = RecurringMessage::cron($expression, $message, $timezone);
        $trigger = $recurring->getTrigger();
        $hour = explode(' ', (string) $trigger)[1] ?? '*';

        return str_starts_with($hour, '*') ? $recurring : RecurringMessage::trigger(new self($trigger, $timezone), $message);
    }

    /**
     * The clock of the place is read as if it were in UTC, where each day has
     * 24 hours, and the time it shows then becomes the instant it came first.
     */
    public function getNextRunDate(DateTimeImmutable $run): DateTimeImmutable
    {
        $cron = new CronExpression((string) $this->trigger);
        $shown = new DateTimeImmutable('@' . ($run->getTimestamp() + $this->zone->getOffset($run)));

        do {
            $shown = DateTimeImmutable::createFromMutable($cron->getNextRunDate($shown, 0, false, 'UTC'));
            $next = $this->firstInstant($shown->getTimestamp());
            // The clock went back, and this hour ran before it did.
        } while ($next <= $run->getTimestamp());

        return (new DateTimeImmutable('@' . $next))->setTimezone($this->zone);
    }

    /**
     * When the clock of the place first shows this time, or the change that
     * jumps over it.
     *
     * @param int $shown the time on the clock, as seconds in UTC
     */
    private function firstInstant(int $shown): int
    {
        $offset = $this->zone->getOffset(new DateTimeImmutable('@' . ($shown - 2 * 86_400)));

        foreach ($this->changes($shown - 2 * 86_400, $shown + 2 * 86_400) as [$at, $before, $after]) {
            if ($shown < $at + $before) {
                break;
            }

            if ($shown < $at + $after) {
                return $at;
            }

            $offset = $after;
        }

        return $shown - $offset;
    }

    /**
     * @return list<array{int, int, int}> each change after `$from` and until `$to`: when, and the seconds from UTC before and after it
     */
    private function changes(int $from, int $to): array
    {
        $changes = [];
        $before = null;

        // The first entry is the state at `$from`; a zone that is only an offset has none.
        foreach ($this->zone->getTransitions($from, $to) ?: [] as $transition) {
            if ($before !== null && $transition['ts'] > $from) {
                $changes[] = [$transition['ts'], $before, $transition['offset']];
            }

            $before = $transition['offset'];
        }

        return $changes;
    }
}
