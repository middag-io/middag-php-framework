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

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use Symfony\Component\Messenger\Envelope;
use Throwable;

/**
 * One `#[RecurringCommand]`, read at compile time. It is the single
 * construction path of the command: the schedule and a host both call
 * {@see self::createCommand()}.
 *
 * @api
 */
final readonly class RecurringCommandDeclaration
{
    /**
     * @param class-string         $commandClass
     * @param array<string, mixed> $arguments
     * @param null|list<string>    $transports
     */
    public function __construct(
        public string $commandClass,
        public string $schedule,
        public RecurrenceKind $kind,
        public ?string $cron = null,
        public int|string|null $frequency = null,
        public ?string $timezone = null,
        public ?int $jitter = null,
        public array $arguments = [],
        public ?array $transports = null,
        public ?string $from = null,
        public ?string $until = null,
    ) {
        if ($kind === RecurrenceKind::Cron && $cron === null) {
            throw new InvalidArgumentException(sprintf('A cron declaration of "%s" needs an expression.', $commandClass));
        }

        if ($kind === RecurrenceKind::Frequency && $frequency === null) {
            throw new InvalidArgumentException(sprintf('A frequency declaration of "%s" needs a frequency.', $commandClass));
        }
    }

    /**
     * The name of this declaration, apart from any other of the same class: 8
     * hexadecimal digits of what it declares, the same in every process.
     */
    public function id(): string
    {
        return substr(hash('sha256', serialize([
            $this->commandClass, $this->schedule, $this->kind->value, $this->cron, $this->frequency,
            $this->timezone, $this->arguments, $this->transports, $this->from, $this->until,
        ])), 0, 8);
    }

    /**
     * Builds the command through its constructor with the named arguments.
     */
    public function createCommand(): object
    {
        return new ($this->commandClass)(...$this->arguments);
    }

    /**
     * The command as a scheduler sends it: with the name of this declaration, so
     * that a run that goes to a queue keeps the turn ({@see QueuedTurns}).
     */
    public function createEnvelope(): Envelope
    {
        return new Envelope($this->createCommand(), [new DeclarationStamp($this->id())]);
    }

    /**
     * When a cron declaration that names a zone runs next after `$run`, on the
     * clock of that zone: an hour that the clock jumps over runs at the change,
     * and one that comes twice runs once. `null` for any other declaration. It
     * is for a host whose own schedule knows no zone.
     */
    public function nextRunInItsZone(DateTimeImmutable $run): ?DateTimeImmutable
    {
        if ($this->kind !== RecurrenceKind::Cron || $this->timezone === null) {
            return null;
        }

        return PlaceHourTrigger::cron((string) $this->cron, $this->createCommand(), $this->timezone)->getTrigger()->getNextRunDate($run);
    }

    /**
     * The fixed frequency in seconds; `null` for a cron declaration and for a
     * calendar interval (months, years, or a relative form with no fixed length).
     */
    public function frequencySeconds(): ?int
    {
        if ($this->kind !== RecurrenceKind::Frequency || $this->frequency === null) {
            return null;
        }

        $frequency = $this->frequency;

        if (is_int($frequency) || ctype_digit($frequency)) {
            $seconds = (int) $frequency;

            return $seconds > 0 ? $seconds : null;
        }

        if ($frequency[0] === 'P') {
            $interval = new DateInterval($frequency);
        } else {
            try {
                $interval = @DateInterval::createFromDateString($frequency);
            } catch (Throwable) {
                return null;
            }
        }

        if ($interval->y !== 0 || $interval->m !== 0) {
            return null;
        }

        $seconds = $interval->d * 86400 + $interval->h * 3600 + $interval->i * 60 + $interval->s;

        return $seconds > 0 ? $seconds : null;
    }
}
