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
 * A union type handles every class of the union.
 *
 * @internal
 */
#[AsMessageHandler]
final class UnionHandler
{
    public function __invoke(OtherMessage|RecordCommand $message): void
    {
        HandlerLog::record('union:' . $message::class);
    }
}
