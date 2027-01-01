<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use ArrayObject;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Bus\Attribute\RecurringCommand;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Kernel\Container\SyntheticDecorationPass;
use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Middag\Framework\Tests\Bus\Fixture\Recurring\ArgumentCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\ComponentScheduleProvider;
use Middag\Framework\Tests\Bus\Fixture\Recurring\HashedCronCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\HashedCronNotStringableCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\InvalidCronCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\InvalidFrequencyCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\MissingArgumentCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\MixedScheduleCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\MixedScheduleTask;
use Middag\Framework\Tests\Bus\Fixture\Recurring\NightlyCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\NightlyComponentCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\NonScalarArgumentCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\RecurringHandler;
use Middag\Framework\Tests\Bus\Fixture\Recurring\TwoSchedulesCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\UnknownArgumentCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\ZonedCommand;
use Middag\Framework\Tests\Bus\Support\RecurringContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

/**
 * The compile-time half of `#[RecurringCommand]`: the attribute's own
 * validation, the checks of `RecurringCommandPass`, and the schedule services it
 * registers (FW-008, Scheduler).
 *
 * @internal
 */
#[CoversClass(RecurringCommand::class)]
#[CoversClass(RecurringCommandPass::class)]
final class RecurringCommandPassTest extends TestCase
{
    /**
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('invalidAttributes')]
    public function theAttributeConstructorRejectsAnInvalidCombination(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RecurringCommand(...$arguments);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidAttributes(): iterable
    {
        yield 'neither cron nor every' => [[]];

        yield 'both cron and every' => [['cron' => '* * * * *', 'every' => 60]];

        yield 'timezone with every' => [['every' => 60, 'timezone' => 'UTC']];

        yield 'from with cron' => [['cron' => '* * * * *', 'from' => '2026-01-01']];

        yield 'until with cron' => [['cron' => '* * * * *', 'until' => '2026-01-01']];

        yield 'empty schedule name' => [['cron' => '* * * * *', 'schedule' => '']];

        yield 'negative jitter' => [['cron' => '* * * * *', 'jitter' => -1]];
    }

    #[Test]
    public function theAttributeAcceptsEitherFormAndKeepsTheDefaults(): void
    {
        $cron = new RecurringCommand(cron: '0 3 * * *', timezone: 'Europe/Paris');
        $every = new RecurringCommand(every: 'PT1H', from: '2026-01-01', until: '2027-01-01', jitter: 30);

        self::assertSame('default', $cron->schedule);
        self::assertSame([], $cron->arguments);
        self::assertNull($cron->transports);
        self::assertSame('PT1H', $every->every);
    }

    #[Test]
    public function namedArgumentsReachTheConstructorOfTheCommand(): void
    {
        $catalog = $this->catalog([ArgumentCommand::class]);

        $command = $catalog->forSchedule('args')[0]->createCommand();

        self::assertInstanceOf(ArgumentCommand::class, $command);
        self::assertSame('sync', $command->name);
        self::assertSame(5, $command->limit, 'a parameter with a default needs no argument');
        self::assertSame(['a', 'b'], $command->tags);
    }

    #[Test]
    public function aMissingRequiredArgumentFailsTheCompileNamingTheClassAndTheParameter(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(MissingArgumentCommand::class);
        $this->expectExceptionMessage('"required"');

        RecurringContainer::bare([MissingArgumentCommand::class])->compile();
    }

    #[Test]
    public function anUnknownArgumentFailsTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(UnknownArgumentCommand::class);
        $this->expectExceptionMessage('"nope"');

        RecurringContainer::bare([UnknownArgumentCommand::class])->compile();
    }

    #[Test]
    public function aNonScalarArgumentFailsTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(NonScalarArgumentCommand::class);

        RecurringContainer::bare([NonScalarArgumentCommand::class])->compile();
    }

    #[Test]
    public function anInvalidCronExpressionFailsTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(InvalidCronCommand::class);
        $this->expectExceptionMessage('not a cron');

        RecurringContainer::bare([InvalidCronCommand::class])->compile();
    }

    #[Test]
    public function anInvalidFrequencyFailsTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(InvalidFrequencyCommand::class);

        RecurringContainer::bare([InvalidFrequencyCommand::class])->compile();
    }

    #[Test]
    public function aHashedCronExpressionNeedsAStringableCommand(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(HashedCronNotStringableCommand::class);
        $this->expectExceptionMessage('Stringable');

        RecurringContainer::bare([HashedCronNotStringableCommand::class])->compile();
    }

    #[Test]
    public function aHashedCronExpressionWithAStringableCommandCompiles(): void
    {
        $catalog = $this->catalog([HashedCronCommand::class]);

        self::assertSame('# 3 * * *', $catalog->forSchedule('hashed')[0]->cron);
    }

    #[Test]
    public function theProviderIdIsMiddagRecurringCommandsPlusTheScheduleName(): void
    {
        $container = RecurringContainer::bare([NightlyCommand::class, TwoSchedulesCommand::class]);
        $container->compile();

        self::assertTrue($container->has('middag.recurring_commands.default'));
        self::assertTrue($container->has('middag.recurring_commands.multi'));
        self::assertFalse($container->has('scheduler.provider.default'), 'the id of AddScheduleMessengerPass is not taken');

        $multi = $container->get('middag.recurring_commands.multi');
        self::assertInstanceOf(Schedule::class, $multi);
        self::assertCount(2, $multi->getRecurringMessages(), 'a repeated attribute is two messages in one schedule');
    }

    #[Test]
    public function theProviderIsTaggedForTheSchedulerWithItsName(): void
    {
        /** @var ArrayObject<string, mixed> $seen */
        $seen = new ArrayObject();

        $container = RecurringContainer::bare([NightlyCommand::class]);
        $container->addCompilerPass(new readonly class($seen) implements CompilerPassInterface {
            /** @param ArrayObject<string, mixed> $seen */
            public function __construct(private ArrayObject $seen) {}

            public function process(ContainerBuilder $container): void
            {
                $this->seen['tags'] = $container->getDefinition('middag.recurring_commands.default')->getTag('scheduler.schedule_provider');
            }
        });
        $container->compile();

        self::assertSame([['name' => 'default']], $seen['tags']);
    }

    #[Test]
    public function aComponentProviderThatIsGivenReadyStopsTheCompileAndTheErrorSaysWhatToDo(): void
    {
        $container = RecurringContainer::bare([NightlyComponentCommand::class]);
        $container->register('app.schedule')->setSynthetic(true)->addTag('scheduler.schedule_provider', ['name' => 'component']);
        $container->addCompilerPass(new SyntheticDecorationPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, SyntheticDecorationPass::PRIORITY);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The service "app.schedule" is synthetic, so set() gives it only after the compile, and nothing can be put around it: "middag.recurring_commands.component".');

        $container->compile();
    }

    #[Test]
    public function aComponentProviderOfTheSameNameIsDecoratedNotReplaced(): void
    {
        $container = RecurringContainer::bare(
            [ComponentScheduleProvider::class, NightlyComponentCommand::class],
            [ComponentScheduleProvider::class],
        );
        $container->compile();

        $schedule = $container->get(ComponentScheduleProvider::class)->getSchedule();

        self::assertInstanceOf(Schedule::class, $schedule);
        self::assertCount(2, $schedule->getRecurringMessages(), 'the component message and the declared command');
    }

    #[Test]
    public function aRecurringCommandAndACronTaskShareOneSchedule(): void
    {
        HandlerLog::reset();
        $container = RecurringContainer::build(
            [MixedScheduleCommand::class, MixedScheduleTask::class, RecurringHandler::class],
            publicIds: ['scheduler.provider.mixed'],
        );

        $schedule = $container->get('scheduler.provider.mixed');

        self::assertInstanceOf(Schedule::class, $schedule);
        self::assertCount(2, $schedule->getRecurringMessages(), 'the command and the service call, decorating not replacing');
        self::assertTrue($container->has('messenger.transport.scheduler_mixed'));
    }

    /**
     * @param list<null|string> $zones
     */
    #[Test]
    #[DataProvider('zones')]
    public function aTimeWithNoZoneIsInTheOneOfTheApplication(?string $timezone, array $zones, ?string $from): void
    {
        $container = RecurringContainer::bare([ZonedCommand::class], [RecurringCommandCatalog::class]);

        if ($timezone !== null) {
            $container->setParameter(RecurringCommandPass::TIMEZONE_PARAMETER, $timezone);
        }

        $container->compile();
        $declarations = $container->get(RecurringCommandCatalog::class)->forSchedule('zones');

        self::assertSame($zones, array_column($declarations, 'timezone'));
        self::assertSame($from, $declarations[2]->from);
    }

    /**
     * @return iterable<string, array{null|string, list<null|string>, string}>
     */
    public static function zones(): iterable
    {
        yield 'a host that says nothing decides for itself' => [null, ['Europe/Paris', null, null], '2026-07-01 05:00'];

        yield 'UTC' => ['UTC', ['Europe/Paris', 'UTC', null], '2026-07-01 05:00 UTC'];

        yield 'a place' => ['America/New_York', ['Europe/Paris', 'America/New_York', null], '2026-07-01 05:00 America/New_York'];
    }

    #[Test]
    public function theScheduleRunsInTheZoneOfTheApplicationWhateverTheServerHas(): void
    {
        $server = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');

        try {
            $container = RecurringContainer::bare([ZonedCommand::class]);
            $container->setParameter(RecurringCommandPass::TIMEZONE_PARAMETER, 'America/New_York');
            $container->compile();

            $runs = array_map(
                static fn (RecurringMessage $message): ?int => $message->getTrigger()->getNextRunDate(new DateTimeImmutable('2026-06-30T12:00Z'))?->getTimestamp(),
                $container->get(RecurringCommandPass::PROVIDER_PREFIX . 'zones')->getRecurringMessages(),
            );
        } finally {
            date_default_timezone_set($server);
        }

        self::assertSame(array_map(strtotime(...), ['2026-07-01T01:00Z', '2026-07-01T07:00Z', '2026-07-01T09:00Z']), array_values($runs));
    }

    #[Test]
    public function aCronTaskOfSymfonyRunsInTheSameZone(): void
    {
        $container = RecurringContainer::build(
            [MixedScheduleCommand::class, MixedScheduleTask::class, RecurringHandler::class],
            publicIds: ['scheduler.provider.mixed'],
            customize: static function (ContainerBuilder $container): void {
                $container->setParameter(RecurringCommandPass::TIMEZONE_PARAMETER, 'America/New_York');
            },
        );

        $runs = array_map(
            static fn (RecurringMessage $message): ?string => $message->getTrigger()->getNextRunDate(new DateTimeImmutable('2026-07-01T00:00Z'))?->setTimezone(new DateTimeZone('UTC'))->format('H:i'),
            $container->get('scheduler.provider.mixed')->getRecurringMessages(),
        );

        self::assertContains('09:00', $runs, 'five in the morning of New York, for the task of Symfony');
    }

    #[Test]
    public function aZoneThatDoesNotExistFailsTheCompile(): void
    {
        $container = RecurringContainer::bare([ZonedCommand::class]);
        $container->setParameter(RecurringCommandPass::TIMEZONE_PARAMETER, 'Mars/Olympus');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(RecurringCommandPass::TIMEZONE_PARAMETER);

        $container->compile();
    }

    #[Test]
    public function aContainerWithNoDeclarationHasAnEmptyCatalog(): void
    {
        $catalog = $this->catalog([]);

        self::assertSame([], $catalog->all());
        self::assertFalse($catalog->hasCron());
    }

    #[Test]
    public function registerAddsThePassOnceAndIsRegisteredTellsBeforeFromAfter(): void
    {
        $container = new ContainerBuilder();

        self::assertFalse(RecurringCommandPass::isRegistered($container), 'a fresh builder has no pass');

        RecurringCommandPass::register($container);
        self::assertTrue(RecurringCommandPass::isRegistered($container));

        RecurringCommandPass::register($container);

        $passes = array_filter(
            $container->getCompiler()->getPassConfig()->getBeforeOptimizationPasses(),
            static fn (CompilerPassInterface $pass): bool => $pass instanceof RecurringCommandPass,
        );
        self::assertCount(1, $passes, 'a second register() adds no second pass');
        self::assertArrayHasKey(RecurringCommand::class, $container->getAttributeAutoconfigurators(), 'the attribute is autoconfigured');
    }

    /**
     * @param list<class-string> $classes
     */
    private function catalog(array $classes): RecurringCommandCatalog
    {
        $container = RecurringContainer::bare($classes, [RecurringCommandCatalog::class]);
        $container->compile();

        $catalog = $container->get(RecurringCommandCatalog::class);
        self::assertInstanceOf(RecurringCommandCatalog::class, $catalog);

        return $catalog;
    }
}
