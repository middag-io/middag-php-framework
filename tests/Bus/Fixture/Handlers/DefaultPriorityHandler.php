<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\Handlers;

use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs in the order of its `priority`: higher first.
 *
 * @internal
 */
#[AsMessageHandler(priority: 0)]
final class DefaultPriorityHandler
{
    public function __invoke(RecordCommand $command): void
    {
        HandlerLog::record('DefaultPriorityHandler');
    }
}
