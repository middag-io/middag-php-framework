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
 * `handles` and `method` on the class: the argument type is not read.
 *
 * @internal
 */
#[AsMessageHandler(handles: RecordCommand::class, method: 'run')]
final class HandlesHandler
{
    public function run(object $message): void
    {
        HandlerLog::record('handles:' . $message::class);
    }
}
