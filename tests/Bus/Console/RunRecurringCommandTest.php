<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Console;

use Middag\Framework\Bus\Console\RunRecurringCommand;
use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\Framework\Tests\Bus\Fixture\Recurring\ArgumentCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\HourlyCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\NightlyCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * `middag:recurring:run` builds one recurring command from the catalog and
 * dispatches it as received, so it is handled in this process and never sent.
 *
 * @internal
 */
#[CoversClass(RunRecurringCommand::class)]
final class RunRecurringCommandTest extends TestCase
{
    /** @var list<Envelope> */
    private array $dispatched = [];

    #[Test]
    public function theCommandIsBuiltWithItsArgumentsAndHandledHere(): void
    {
        $tester = $this->tester([
            new RecurringCommandDeclaration(ArgumentCommand::class, 'default', RecurrenceKind::Frequency, frequency: 60, arguments: ['name' => 'nightly', 'limit' => 2]),
        ]);

        self::assertSame(Command::SUCCESS, $tester->execute(['recurring' => ArgumentCommand::class]));
        self::assertCount(1, $this->dispatched);
        self::assertInstanceOf(ArgumentCommand::class, $this->dispatched[0]->getMessage());
        self::assertEquals(new ArgumentCommand(name: 'nightly', limit: 2), $this->dispatched[0]->getMessage());
        self::assertInstanceOf(ReceivedStamp::class, $this->dispatched[0]->last(ReceivedStamp::class), 'received, so the send middleware never routes it to a transport');
    }

    #[Test]
    public function aUniqueShortNameIsEnough(): void
    {
        $tester = $this->tester([
            new RecurringCommandDeclaration(NightlyCommand::class, 'default', RecurrenceKind::Cron, cron: '0 3 * * *'),
            new RecurringCommandDeclaration(HourlyCommand::class, 'default', RecurrenceKind::Frequency, frequency: 3600),
        ]);

        self::assertSame(Command::SUCCESS, $tester->execute(['recurring' => 'nightlycommand']));
        self::assertInstanceOf(NightlyCommand::class, $this->dispatched[0]->getMessage());
    }

    #[Test]
    public function anUnknownCommandFailsAndListsTheKnownOnes(): void
    {
        $tester = $this->tester([new RecurringCommandDeclaration(HourlyCommand::class, 'default', RecurrenceKind::Frequency, frequency: 3600)]);

        self::assertSame(Command::FAILURE, $tester->execute(['recurring' => 'Missing']));
        self::assertStringContainsString(HourlyCommand::class, $tester->getDisplay());
        self::assertSame([], $this->dispatched);
    }

    #[Test]
    public function aShortNameOfTwoClassesIsRefused(): void
    {
        $tester = $this->tester([
            new RecurringCommandDeclaration(NightlyCommand::class, 'default', RecurrenceKind::Cron, cron: '0 3 * * *'),
            new RecurringCommandDeclaration(NightlyCommand::class, 'other', RecurrenceKind::Cron, cron: '0 4 * * *'),
            new RecurringCommandDeclaration(Fixture\NightlyCommand::class, 'default', RecurrenceKind::Cron, cron: '0 5 * * *'),
        ]);

        self::assertSame(Command::FAILURE, $tester->execute(['recurring' => 'NightlyCommand']));
        self::assertStringContainsString('more than one', $tester->getDisplay());
        self::assertSame([], $this->dispatched);
    }

    /**
     * @param list<RecurringCommandDeclaration> $declarations
     */
    private function tester(array $declarations): CommandTester
    {
        $bus = new class($this->dispatched) implements MessageBusInterface {
            /** @param list<Envelope> $dispatched */
            public function __construct(private array &$dispatched) {}

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);
                $this->dispatched[] = $envelope;

                return $envelope;
            }
        };

        return new CommandTester(new RunRecurringCommand(new RecurringCommandCatalog($declarations), $bus));
    }
}
