<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use InvalidArgumentException;
use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\Framework\Tests\Bus\Fixture\Recurring\ArgumentCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\HourlyCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\NightlyCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The read API a host projects onto its own scheduler (FW-008, Scheduler).
 *
 * @internal
 */
#[CoversClass(RecurringCommandCatalog::class)]
#[CoversClass(RecurringCommandDeclaration::class)]
final class RecurringCommandCatalogTest extends TestCase
{
    #[Test]
    public function allAndForScheduleReadTheDeclarations(): void
    {
        $catalog = new RecurringCommandCatalog([$this->cron(), $this->every('1 hour', 'hourly'), $this->every(60)]);

        self::assertCount(3, $catalog->all());
        self::assertCount(1, $catalog->forSchedule('hourly'));
        self::assertCount(2, $catalog->forSchedule('default'));
        self::assertSame([], $catalog->forSchedule('unknown'));
    }

    #[Test]
    public function hasCronIsTrueOnlyWhenADeclarationUsesACronExpression(): void
    {
        self::assertFalse((new RecurringCommandCatalog())->hasCron());
        self::assertFalse((new RecurringCommandCatalog([$this->every(60)]))->hasCron());
        self::assertTrue((new RecurringCommandCatalog([$this->every(60), $this->cron()]))->hasCron());
    }

    #[Test]
    public function createCommandBuildsTheCommandFromTheNamedArguments(): void
    {
        $declaration = new RecurringCommandDeclaration(
            ArgumentCommand::class,
            'default',
            RecurrenceKind::Frequency,
            frequency: 60,
            arguments: ['name' => 'x', 'limit' => 9],
        );

        $command = $declaration->createCommand();

        self::assertInstanceOf(ArgumentCommand::class, $command);
        self::assertSame('x', $command->name);
        self::assertSame(9, $command->limit);
        self::assertEquals($command, $declaration->createCommand(), 'every call builds the same command');
        self::assertNotSame($command, $declaration->createCommand());
    }

    #[Test]
    #[DataProvider('frequencies')]
    public function frequencySecondsIsFixedOrNullForACalendarInterval(int|string $frequency, ?int $seconds): void
    {
        self::assertSame($seconds, $this->every($frequency)->frequencySeconds());
    }

    /**
     * @return iterable<string, array{int|string, null|int}>
     */
    public static function frequencies(): iterable
    {
        yield 'seconds as int' => [3600, 3600];

        yield 'seconds as digit string' => ['90', 90];

        yield 'relative hour' => ['1 hour', 3600];

        yield 'relative mixed' => ['1 hour 30 minutes', 5400];

        yield 'iso hour' => ['PT1H', 3600];

        yield 'iso day' => ['P1D', 86400];

        yield 'iso week' => ['P1W', 604800];

        yield 'relative month' => ['1 month', null];

        yield 'iso month' => ['P1M', null];

        yield 'iso year' => ['P1Y', null];

        yield 'relative weekday has no fixed length' => ['next monday', null];
    }

    #[Test]
    public function frequencySecondsIsNullForACronDeclaration(): void
    {
        self::assertNull($this->cron()->frequencySeconds());
    }

    #[Test]
    public function aDeclarationNeedsTheFieldOfItsKind(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RecurringCommandDeclaration(NightlyCommand::class, 'default', RecurrenceKind::Cron);
    }

    private function cron(): RecurringCommandDeclaration
    {
        return new RecurringCommandDeclaration(NightlyCommand::class, 'default', RecurrenceKind::Cron, cron: '0 3 * * *');
    }

    private function every(int|string $frequency, string $schedule = 'default'): RecurringCommandDeclaration
    {
        return new RecurringCommandDeclaration(HourlyCommand::class, $schedule, RecurrenceKind::Frequency, frequency: $frequency);
    }
}
