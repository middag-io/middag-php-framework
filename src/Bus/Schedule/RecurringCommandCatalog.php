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

use LogicException;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Every `#[RecurringCommand]` of the container, built at compile time, so a host
 * reads cron against frequency without reflection and without a running
 * scheduler. A host maps it onto its own task system and, on each firing,
 * dispatches {@see RecurringCommandDeclaration::createCommand()} on the bus.
 *
 * @api
 */
final readonly class RecurringCommandCatalog
{
    /**
     * @param list<RecurringCommandDeclaration> $declarations
     */
    public function __construct(private array $declarations = []) {}

    /**
     * The declarations of the catalog a builder holds, read at compile time,
     * for an adapter's compiler pass that checks them (a host that refuses a
     * schedule it cannot run, say). An adapter reads them here and never the
     * arguments of the catalog definition, whose shape may change in any
     * release.
     *
     * `RecurringCommandPass` writes the catalog in `TYPE_BEFORE_OPTIMIZATION`
     * at priority {@see RecurringCommandPass::PRIORITY}
     * (10): a pass reads it there at a lower priority, or in any later pass
     * type. On a builder without the pass the list is empty.
     *
     * @return list<RecurringCommandDeclaration>
     *
     * @throws LogicException when the pass is registered and has not run yet, so a check made too early fails instead of seeing no command
     */
    public static function declarationsFrom(ContainerBuilder $container): array
    {
        if (!$container->hasParameter(RecurringCommandPass::READY_PARAMETER)) {
            if (RecurringCommandPass::isRegistered($container)) {
                throw new LogicException(\sprintf('The recurring commands are read before %s ran: register the reading pass in TYPE_BEFORE_OPTIMIZATION below priority %d, or in a later pass type.', RecurringCommandPass::class, RecurringCommandPass::PRIORITY));
            }

            return [];
        }

        if (!$container->hasDefinition(self::class)) {
            return [];
        }

        $entries = $container->getDefinition(self::class)->getArgument(0);
        $declarations = [];

        foreach (\is_array($entries) ? $entries : [] as $entry) {
            if ($entry instanceof RecurringCommandDeclaration) {
                $declarations[] = $entry;
            } elseif ($entry instanceof Definition && RecurringCommandDeclaration::class === $entry->getClass()) {
                $declarations[] = new RecurringCommandDeclaration(...array_values($entry->getArguments()));
            }
        }

        return $declarations;
    }

    /**
     * @return list<RecurringCommandDeclaration>
     */
    public function all(): array
    {
        return $this->declarations;
    }

    /**
     * @return list<RecurringCommandDeclaration>
     */
    public function forSchedule(string $name): array
    {
        return array_values(array_filter(
            $this->declarations,
            static fn (RecurringCommandDeclaration $declaration): bool => $declaration->schedule === $name,
        ));
    }

    /**
     * Whether any declaration recurs by a cron expression.
     */
    public function hasCron(): bool
    {
        foreach ($this->declarations as $declaration) {
            if ($declaration->kind === RecurrenceKind::Cron) {
                return true;
            }
        }

        return false;
    }
}
