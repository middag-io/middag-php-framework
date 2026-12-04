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
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * `*` handles every message.
 *
 * @internal
 */
#[AsMessageHandler(handles: '*')]
final class WildcardHandler
{
    public function __invoke(object $message): void
    {
        HandlerLog::record('wildcard:' . $message::class);
    }
}
