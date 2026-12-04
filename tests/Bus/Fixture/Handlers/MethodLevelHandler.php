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
use Middag\Framework\Tests\Bus\Fixture\OtherMessage;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Two handler methods on one class, each marked on its own.
 *
 * @internal
 */
final class MethodLevelHandler
{
    #[AsMessageHandler]
    public function onRecord(RecordCommand $command): void
    {
        HandlerLog::record('method:record:' . $command->value);
    }

    #[AsMessageHandler]
    public function onOther(OtherMessage $message): void
    {
        HandlerLog::record('method:other:' . $message->value);
    }
}
