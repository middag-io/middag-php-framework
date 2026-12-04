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
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Handles the follow-up message.
 *
 * @internal
 */
#[AsMessageHandler]
final class OtherMessageHandler
{
    public function __invoke(OtherMessage $message): void
    {
        HandlerLog::record('other:' . $message->value);
    }
}
