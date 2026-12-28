<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging\Handler;

use Middag\Framework\Logging\DebugSwitch;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\HandlerWrapper;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Gives a record to the wrapped handler when it has the normal level, or more,
 * and gives the ones below it only while the {@see DebugSwitch} of the part is on.
 *
 * @internal
 */
final class DebugSwitchHandler extends HandlerWrapper
{
    public function __construct(
        HandlerInterface $handler,
        private readonly DebugSwitch $switch,
        private readonly string $part,
        private readonly Level $normal = Level::Info,
    ) {
        parent::__construct($handler);
    }

    public function isHandling(LogRecord $record): bool
    {
        return ($record->level->value >= $this->normal->value || $this->switch->isOn($this->part)) && parent::isHandling($record);
    }

    public function handle(LogRecord $record): bool
    {
        return $this->isHandling($record) && parent::handle($record);
    }

    public function handleBatch(array $records): void
    {
        parent::handleBatch(array_values(array_filter($records, $this->isHandling(...))));
    }
}
