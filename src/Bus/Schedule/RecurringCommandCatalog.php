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
