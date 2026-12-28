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

    public function getNextRunDate(DateTimeImmutable $run): ?DateTimeImmutable
    {
        $next = $this->trigger->getNextRunDate($run);

        while ($next instanceof DateTimeImmutable && ($this->cameBefore($next) || !$this->isOfTheExpression($next))) {
            $next = $this->trigger->getNextRunDate($next);
        }

        return $next instanceof DateTimeImmutable ? $this->atTheChange($run, $next) ?? $next : null;
    }

    /**
     * Whether the clock of the place already showed this time, before it went back.
     */
    private function cameBefore(DateTimeImmutable $time): bool
    {
        foreach ($this->changes($time->getTimestamp() - 86_400, $time->getTimestamp()) as [$at, $before, $after]) {
            if ($after < $before && $time->getTimestamp() < $at + $before - $after) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the clock of the place shows a time of the expression. For an
     * hour that does not exist, the cron library answers one that is not.
     */
    private function isOfTheExpression(DateTimeImmutable $time): bool
    {
        $shown = new DateTimeImmutable('@' . ($time->getTimestamp() + $this->zone->getOffset($time)));

        return (new CronExpression((string) $this->trigger))->isDue($shown, 'UTC');
    }

    /**
     * The first change of the clock, after `$run` and until `$next`, that jumps
     * over a time of the expression.
     */
    private function atTheChange(DateTimeImmutable $run, DateTimeImmutable $next): ?DateTimeImmutable
    {
        foreach ($this->changes($run->getTimestamp(), $next->getTimestamp()) as [$at, $before, $after]) {
            if ($after <= $before) {
                continue;
            }

            // The hours that the clock skips, written as if they were in UTC.
            $skipped = new DateTimeImmutable('@' . ($at + $before));
            $due = (new CronExpression((string) $this->trigger))->getNextRunDate($skipped, 0, true, 'UTC');

            if ($due->getTimestamp() < $at + $after) {
                return (new DateTimeImmutable('@' . $at))->setTimezone($next->getTimezone());
            }
        }

        return null;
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
