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
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\MessageBusFactory;
use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\Framework\Bus\Schedule\ScheduleTurns;
use Middag\Framework\Tests\Bus\Fixture\Recurring\ArgumentCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\HourlyCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\NightlyCommand;
use Middag\Framework\Tests\Bus\Fixture\UserContext\SentMessage;
use Middag\Framework\Tests\Bus\Fixture\UserContext\SettableUserContextResolver;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\PdoStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;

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

    /** @var list<array<string, string>> the context of each line of the log */
    private array $logged = [];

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

        self::assertSame(Command::INVALID, $tester->execute(['recurring' => 'Missing']));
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

        self::assertSame(Command::INVALID, $tester->execute(['recurring' => 'NightlyCommand']));
        self::assertStringContainsString('more than one', $tester->getDisplay());
        self::assertSame([], $this->dispatched);
    }

    #[Test]
    public function aClassDeclaredTwiceNeedsTheIdOfOneDeclaration(): void
    {
        $first = new RecurringCommandDeclaration(ArgumentCommand::class, 'default', RecurrenceKind::Cron, cron: '0 3 * * *', arguments: ['name' => 'first']);
        $second = new RecurringCommandDeclaration(ArgumentCommand::class, 'default', RecurrenceKind::Cron, cron: '0 4 * * *', arguments: ['name' => 'second']);
        $tester = $this->tester([$first, $second]);

        self::assertNotSame($first->id(), $second->id());
        self::assertSame(Command::INVALID, $tester->execute(['recurring' => ArgumentCommand::class]), 'it does not choose one in silence');
        self::assertStringContainsString('ArgumentCommand#' . $first->id(), $tester->getDisplay());
        self::assertStringContainsString('ArgumentCommand#' . $second->id(), $tester->getDisplay());
        self::assertSame([], $this->dispatched);

        self::assertSame(Command::SUCCESS, $tester->execute(['recurring' => 'ArgumentCommand#' . $first->id()]));
        self::assertEquals(new ArgumentCommand(name: 'first'), $this->dispatched[0]->getMessage());
    }

    #[Test]
    public function aRunByHandDoesNotRunOverAnother(): void
    {
        $declaration = new RecurringCommandDeclaration(NightlyCommand::class, 'default', RecurrenceKind::Cron, cron: '0 3 * * *');
        $locks = new LockFactory(new PdoStore(new PDO('sqlite::memory:')));
        $turns = static fn (): ScheduleTurns => new ScheduleTurns($locks, new ArrayAdapter(), new MockClock(), 'app');
        $tester = $this->tester([$declaration], $turns());
        $answer = null;

        $turns()->run($declaration, static function () use ($tester, &$answer): void {
            $answer = $tester->execute(['recurring' => 'NightlyCommand', '--by' => 'ana']);
        });

        self::assertSame(RunRecurringCommand::ALREADY_RUNNING, $answer);
        self::assertStringContainsString('already running', $tester->getDisplay());
        self::assertSame([], $this->dispatched);

        self::assertSame(Command::SUCCESS, $tester->execute(['recurring' => 'NightlyCommand', '--by' => 'ana']));
        self::assertCount(1, $this->dispatched);
        self::assertSame(['ana', 'ana'], array_column($this->logged, 'by'), 'the record says who asked, and also when it did not run');
        self::assertSame(['warning', 'warning'], array_column($this->logged, 'level'), 'the log of production starts at the warning');
    }

    #[Test]
    public function theSystemAccountIsWhoAskedWhenNobodySays(): void
    {
        $tester = $this->tester([new RecurringCommandDeclaration(NightlyCommand::class, 'default', RecurrenceKind::Cron, cron: '0 3 * * *')]);

        $tester->execute(['recurring' => 'NightlyCommand']);

        self::assertNotSame('', $this->logged[0]['by']);
        self::assertStringContainsString('asked by ' . $this->logged[0]['by'], $tester->getDisplay());
    }

    #[Test]
    public function aDispatchOfTheRecurringCommandsHandlerCarriesNoUserEvenWhenTheProcessHasOne(): void
    {
        $transport = new InMemoryTransport();
        $resolver = new SettableUserContextResolver();
        $resolver->userId = 7;

        $bus = null;
        $bus = (new MessageBusFactory())->create(
            new HandlersLocator([NightlyCommand::class => [static function () use (&$bus): void {
                $bus->dispatch(new SentMessage('follow-up'));
            }]]),
            new SendersLocator([SentMessage::class => ['async']], new ServiceLocator(['async' => static fn (): InMemoryTransport => $transport])),
            userContext: $resolver,
        );
        $tester = new CommandTester(new RunRecurringCommand(
            new RecurringCommandCatalog([new RecurringCommandDeclaration(NightlyCommand::class, 'default', RecurrenceKind::Cron, cron: '0 3 * * *')]),
            $bus,
        ));

        self::assertSame(Command::SUCCESS, $tester->execute(['recurring' => NightlyCommand::class]));
        self::assertCount(1, $transport->getSent());
        $stamp = $transport->getSent()[0]->last(UserContextStamp::class);
        self::assertInstanceOf(UserContextStamp::class, $stamp);
        self::assertNull($stamp->getUserId(), 'run as received with no stamp: the follow-up inherits null, the resolver is not asked');
        self::assertSame(0, $resolver->calls);
    }

    /**
     * @param list<RecurringCommandDeclaration> $declarations
     */
    private function tester(array $declarations, ?RecurringTurnInterface $turn = null): CommandTester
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

        $logger = new class($this->logged) extends AbstractLogger {
            /** @param list<array<string, string>> $logged */
            public function __construct(private array &$logged) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->logged[] = $context + ['level' => $level];
            }
        };

        return new CommandTester(new RunRecurringCommand(new RecurringCommandCatalog($declarations), $bus, $turn, $logger));
    }
}
