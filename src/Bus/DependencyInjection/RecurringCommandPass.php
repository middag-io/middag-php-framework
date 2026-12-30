<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\DependencyInjection;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Middag\Framework\Bus\Attribute\RecurringCommand;
use Middag\Framework\Bus\Console\RetryFailedMessagesCommand;
use Middag\Framework\Bus\Console\RunRecurringCommand;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\Contract\RecurringTurnStoreInterface;
use Middag\Framework\Bus\DeliveryPolicies;
use Middag\Framework\Bus\Schedule\DeclarationStamp;
use Middag\Framework\Bus\Schedule\PlaceHourTrigger;
use Middag\Framework\Bus\Schedule\QueueAwareTurn;
use Middag\Framework\Bus\Schedule\QueuedTurns;
use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Stringable;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Throwable;

/**
 * Turns every `#[RecurringCommand]` into a `RecurringMessage` and into a
 * {@see RecurringCommandCatalog} entry (FW-008, Scheduler).
 *
 * The attribute autoconfigures the resource tag `middag.recurring_command`
 * ({@see self::registerAutoconfiguration()}); this pass reads it with
 * `findTaggedResourceIds()`, validates each declaration, groups the messages by
 * schedule name into one `Schedule` service with the id
 * `middag.recurring_commands.<name>` tagged `scheduler.schedule_provider`, and
 * registers the catalog (tag `middag.host_entry`). Symfony's
 * `AddScheduleMessengerPass`, which runs after it, then registers the
 * `scheduler_<name>` receiver and decorates this provider when the same schedule
 * also holds `#[AsCronTask]`. A provider already tagged for the name (a component's
 * own `#[AsSchedule]` class) is decorated the way that pass does, so it keeps its
 * provider and gains the commands.
 *
 * A compile that fails names the command class and the offending part.
 *
 * @api
 */
final class RecurringCommandPass implements CompilerPassInterface
{
    public const string TAG = 'middag.recurring_command';

    public const int PRIORITY = 10;

    /**
     * Build parameter set when the pass has written the catalog, so
     * {@see RecurringCommandCatalog::declarationsFrom()} tells "not run yet"
     * from "no recurring command"; Symfony removes it before the dump.
     */
    public const string READY_PARAMETER = '.middag.recurring_commands.ready';

    /**
     * Container parameter, optional: the time zone of a declaration that names
     * none, for `#[RecurringCommand]` and for Symfony's own task attributes. An
     * application with no host has it (`UTC`, or the `scheduleTimezone` of
     * `StandaloneApp`). An adapter that does not set it reads `null` in the
     * catalog, and its host decides.
     */
    public const string TIMEZONE_PARAMETER = 'middag.schedule.timezone';

    /** The service id of `middag:recurring:run`. */
    public const string RUN_COMMAND_ID = 'middag.console.recurring_run';

    public const string PROVIDER_PREFIX = 'middag.recurring_commands.';

    private const string SCHEDULE_PROVIDER_TAG = 'scheduler.schedule_provider';

    private const string TASK_TAG = 'scheduler.task';

    /**
     * Registers the attribute autoconfiguration and the pass on any builder. The
     * pass runs below Symfony's autoconfiguration (100) and above
     * `AddScheduleMessengerPass` (0). Idempotent.
     */
    public static function register(ContainerBuilder $container): void
    {
        self::registerAutoconfiguration($container);

        if (self::isRegistered($container)) {
            return;
        }

        $container->addCompilerPass(new self(), PassConfig::TYPE_BEFORE_OPTIMIZATION, self::PRIORITY);
    }

    /**
     * Whether the pass is registered on `$container`.
     */
    public static function isRegistered(ContainerBuilder $container): bool
    {
        foreach ($container->getCompiler()->getPassConfig()->getBeforeOptimizationPasses() as $pass) {
            if ($pass instanceof self) {
                return true;
            }
        }

        return false;
    }

    public static function registerAutoconfiguration(ContainerBuilder $container): void
    {
        $container->registerAttributeForAutoconfiguration(
            RecurringCommand::class,
            static function (ChildDefinition $definition, RecurringCommand $attribute): void {
                $definition->addResourceTag(self::TAG, get_object_vars($attribute));
            },
        );
    }

    public function process(ContainerBuilder $container): void
    {
        /** @var list<RecurringCommandDeclaration> $declarations */
        $declarations = [];
        $messages = [];
        $timezone = $this->timezone($container);

        foreach ($container->findTaggedResourceIds(self::TAG) as $id => $tags) {
            // A tagged resource is a class the discovery registered, so the
            // definition's class (or, without one, the id) names it.
            /** @var class-string $class */
            $class = $container->getDefinition($id)->getClass() ?? $id;

            foreach ($tags as $attributes) {
                $declaration = $this->declaration($class, $attributes, $timezone);
                $this->validate($declaration);

                $declarations[] = $declaration;
                $messages[$declaration->schedule][] = $this->message($declaration);
            }
        }

        $this->nameTheZoneOfTasks($container, $timezone);
        $this->registerProviders($container, $messages);
        $this->registerCatalog($container, $declarations);
    }

    private function timezone(ContainerBuilder $container): ?string
    {
        if (!$container->hasParameter(self::TIMEZONE_PARAMETER)) {
            return null;
        }

        $timezone = $container->getParameterBag()->resolveValue($container->getParameter(self::TIMEZONE_PARAMETER));

        try {
            return (new DateTimeZone(is_string($timezone) ? $timezone : ''))->getName();
        } catch (Throwable $throwable) {
            throw new LogicException(sprintf('The parameter "%s" is not a time zone: %s', self::TIMEZONE_PARAMETER, $throwable->getMessage()), 0, $throwable);
        }
    }

    /**
     * `#[AsCronTask]` and `#[AsPeriodicTask]` with no zone, in the same
     * schedule, run in the same zone.
     */
    private function nameTheZoneOfTasks(ContainerBuilder $container, ?string $timezone): void
    {
        if ($timezone === null) {
            return;
        }

        foreach ($container->findTaggedServiceIds(self::TASK_TAG) as $id => $tags) {
            $definition = $container->getDefinition($id)->clearTag(self::TASK_TAG);

            foreach ($tags as $tag) {
                if (($tag['trigger'] ?? null) === 'cron') {
                    $tag['timezone'] ??= $timezone;
                }

                foreach (['from', 'until'] as $bound) {
                    if (is_string($tag[$bound] ?? null)) {
                        $tag[$bound] = $this->inZone($tag[$bound], $timezone);
                    }
                }

                $definition->addTag(self::TASK_TAG, $tag);
            }
        }
    }

    /**
     * @param class-string         $class
     * @param array<string, mixed> $attributes
     */
    private function declaration(string $class, array $attributes, ?string $timezone): RecurringCommandDeclaration
    {
        $cron = $attributes['cron'] ?? null;
        $every = $attributes['every'] ?? null;
        $transports = $attributes['transports'] ?? null;

        return new RecurringCommandDeclaration(
            $class,
            (string) ($attributes['schedule'] ?? 'default'),
            $cron !== null && $cron !== '' ? RecurrenceKind::Cron : RecurrenceKind::Frequency,
            $cron !== '' ? $cron : null,
            $every !== '' ? $every : null,
            $attributes['timezone'] ?? ($cron !== null && $cron !== '' ? $timezone : null),
            $attributes['jitter'] ?? null,
            (array) ($attributes['arguments'] ?? []),
            $transports === null ? null : array_values((array) $transports),
            $this->inZone($attributes['from'] ?? null, $timezone),
            $this->inZone($attributes['until'] ?? null, $timezone),
        );
    }

    /**
     * The date of an interval with the zone written in it, when it names none.
     */
    private function inZone(?string $date, ?string $timezone): ?string
    {
        if ($date === null || $timezone === null || date_parse($date)['is_localtime']) {
            return $date;
        }

        return $date . ' ' . $timezone;
    }

    private function validate(RecurringCommandDeclaration $declaration): void
    {
        $class = $declaration->commandClass;

        if (!class_exists($class)) {
            throw new LogicException(sprintf('#[RecurringCommand] on "%s": the class does not exist.', $class));
        }

        $this->validateArguments($declaration);
        $this->validateTrigger($declaration);
    }

    private function validateArguments(RecurringCommandDeclaration $declaration): void
    {
        $class = $declaration->commandClass;
        $constructor = (new ReflectionClass($class))->getConstructor();
        $parameters = [];

        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $parameters[$parameter->getName()] = $parameter;
        }

        foreach ($declaration->arguments as $name => $value) {
            if (!isset($parameters[$name])) {
                throw new LogicException(sprintf('#[RecurringCommand] on "%s": the constructor has no parameter "%s".', $class, $name));
            }

            if (!$this->isScalarValue($value)) {
                throw new LogicException(sprintf('#[RecurringCommand] on "%s": argument "%s" must be a scalar, null or a list of those.', $class, $name));
            }
        }

        foreach ($parameters as $name => $parameter) {
            if (!$parameter->isOptional() && !array_key_exists($name, $declaration->arguments)) {
                throw new LogicException(sprintf('#[RecurringCommand] on "%s": the constructor parameter "%s" has no default and is missing from "arguments". A command is built from scalars only; no service is autowired.', $class, $name));
            }
        }
    }

    private function validateTrigger(RecurringCommandDeclaration $declaration): void
    {
        $class = $declaration->commandClass;
        $subject = $declaration->kind === RecurrenceKind::Cron ? $this->cronSubject($declaration) : null;

        try {
            if ($declaration->kind === RecurrenceKind::Cron) {
                if ($declaration->timezone !== null) {
                    new DateTimeZone($declaration->timezone);
                }

                CronExpressionTrigger::fromSpec((string) $declaration->cron, $subject, $declaration->timezone);
            } else {
                new PeriodicalTrigger($declaration->frequency ?? 0, $declaration->from, $declaration->until ?? new DateTimeImmutable('3000-01-01'));
            }
        } catch (Throwable $throwable) {
            throw new LogicException(sprintf('#[RecurringCommand] on "%s": %s', $class, $throwable->getMessage()), 0, $throwable);
        }
    }

    /**
     * Checks the cron expression and returns the hash subject: the string form of
     * the command for a hashed expression, `null` otherwise.
     */
    private function cronSubject(RecurringCommandDeclaration $declaration): ?string
    {
        $expression = (string) $declaration->cron;

        if (preg_match('/(?:^|\s)#/', $expression) !== 1) {
            if (!CronExpression::isValidExpression($expression)) {
                throw new LogicException(sprintf('#[RecurringCommand] on "%s": "%s" is not a valid cron expression.', $declaration->commandClass, $expression));
            }

            return null;
        }

        $command = $declaration->createCommand();

        if (!$command instanceof Stringable) {
            throw new LogicException(sprintf('#[RecurringCommand] on "%s": a hashed cron expression ("%s") needs a Stringable command.', $declaration->commandClass, $expression));
        }

        return (string) $command;
    }

    private function message(RecurringCommandDeclaration $declaration): Definition
    {
        $command = new Definition($declaration->commandClass);

        foreach ($declaration->arguments as $name => $value) {
            $command->setArgument('$' . $name, $value);
        }

        $message = new Definition(Envelope::class, [$command, [new Definition(DeclarationStamp::class, [$declaration->id()])]]);

        if ($declaration->transports !== null && $declaration->transports !== []) {
            $message = new Definition(RedispatchMessage::class, [$message, $declaration->transports]);
        }

        if ($declaration->kind === RecurrenceKind::Cron) {
            $recurring = (new Definition(RecurringMessage::class))
                ->setFactory([$declaration->timezone === null ? RecurringMessage::class : PlaceHourTrigger::class, 'cron'])
                ->setArguments([$declaration->cron, $message, $declaration->timezone]);
        } else {
            $everyArguments = ['$frequency' => $declaration->frequency, '$message' => $message];

            if ($declaration->from !== null) {
                $everyArguments['$from'] = $declaration->from;
            }

            if ($declaration->until !== null) {
                $everyArguments['$until'] = $declaration->until;
            }

            $recurring = (new Definition(RecurringMessage::class))
                ->setFactory([RecurringMessage::class, 'every'])
                ->setArguments($everyArguments);
        }

        if ($declaration->jitter !== null && $declaration->jitter > 0) {
            $recurring->addMethodCall('withJitter', [$declaration->jitter], true);
        }

        return $recurring;
    }

    /**
     * @param array<string, list<Definition>> $messages
     */
    private function registerProviders(ContainerBuilder $container, array $messages): void
    {
        $existing = [];

        foreach ($container->findTaggedServiceIds(self::SCHEDULE_PROVIDER_TAG) as $id => $tags) {
            $existing[$tags[0]['name']] = $id;
        }

        foreach ($messages as $name => $recurring) {
            $schedule = (new Definition(Schedule::class))->addMethodCall('add', $recurring);

            if (isset($existing[$name])) {
                $schedule
                    ->setFactory([new Reference('.inner'), 'getSchedule'])
                    ->setDecoratedService($existing[$name]);
            } else {
                $schedule->addTag(self::SCHEDULE_PROVIDER_TAG, ['name' => $name]);
            }

            $container->setDefinition(self::PROVIDER_PREFIX . $name, $schedule);
        }
    }

    /**
     * @param list<RecurringCommandDeclaration> $declarations
     */
    private function registerCatalog(ContainerBuilder $container, array $declarations): void
    {
        $entries = array_map(
            static fn (RecurringCommandDeclaration $declaration): Definition => new Definition(RecurringCommandDeclaration::class, [
                $declaration->commandClass,
                $declaration->schedule,
                $declaration->kind,
                $declaration->cron,
                $declaration->frequency,
                $declaration->timezone,
                $declaration->jitter,
                $declaration->arguments,
                $declaration->transports,
                $declaration->from,
                $declaration->until,
            ]),
            $declarations,
        );

        $container->setDefinition(
            RecurringCommandCatalog::class,
            (new Definition(RecurringCommandCatalog::class, [$entries]))->addTag(HostVisibilityPass::HOST_ENTRY_TAG),
        );
        $container->setParameter(self::READY_PARAMETER, true);
        $this->keepTheTurnOfQueuedRuns($container);
        $this->giveTheTurnToWhatIsRepeated($container);

        // `middag:recurring:run`, for a console that collects `console.command`;
        // only with a bus to dispatch through, and never over a host's own id.
        if ($container->has(MessageBusInterface::class) && !$container->has(self::RUN_COMMAND_ID)) {
            $container->register(self::RUN_COMMAND_ID, RunRecurringCommand::class)
                ->setArguments([
                    new Reference(RecurringCommandCatalog::class),
                    new Reference(MessageBusInterface::class),
                    new Reference(RecurringTurnInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    new Reference(LoggerInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                ])
                ->addTag('console.command', ['command' => RunRecurringCommand::NAME]);
        }
    }

    /**
     * A person who repeats a failure of a recurring command takes its turn too.
     */
    private function giveTheTurnToWhatIsRepeated(ContainerBuilder $container): void
    {
        $id = MessengerConsoleCommands::FAILED_RETRY;

        if ($container->has(RecurringTurnInterface::class) && $container->hasDefinition($id) && $container->getDefinition($id)->getClass() === RetryFailedMessagesCommand::class) {
            $container->getDefinition($id)->addMethodCall('takeTurns', [
                new Reference(RecurringCommandCatalog::class),
                new Reference(RecurringTurnInterface::class),
                new Reference(MessengerDefinitions::EVENT_DISPATCHER),
            ]);
        }
    }

    /**
     * Where the application or its host says where to keep it, a run that goes to
     * a queue has the turn until it ends.
     */
    private function keepTheTurnOfQueuedRuns(ContainerBuilder $container): void
    {
        if (!$container->has(RecurringTurnStoreInterface::class) || !$container->has(DeliveryPolicies::class) || $container->has(QueuedTurns::class)) {
            return;
        }

        $container->register(QueuedTurns::class, QueuedTurns::class)
            ->setArguments([
                new Reference(RecurringTurnStoreInterface::class),
                new Reference(DeliveryPolicies::class),
                new Reference(LoggerInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                new Reference(SymfonyClockInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            ])
            ->addTag('kernel.event_subscriber')
            ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);

        if ($container->has(RecurringTurnInterface::class)) {
            $container->register('middag.bus.queue_aware_turn', QueueAwareTurn::class)
                ->setDecoratedService(RecurringTurnInterface::class)
                ->setArguments([new Reference('.inner'), new Reference(QueuedTurns::class)]);
        }
    }

    private function isScalarValue(mixed $value): bool
    {
        if ($value === null || is_scalar($value)) {
            return true;
        }

        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }

        foreach ($value as $item) {
            if ($item !== null && !is_scalar($item)) {
                return false;
            }
        }

        return true;
    }
}
