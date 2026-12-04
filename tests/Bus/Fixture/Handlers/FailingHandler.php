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

use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommand;
use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Always fails: the retry and failure listeners take over in a worker.
 *
 * @internal
 */
#[AsMessageHandler]
final class FailingHandler
{
    public function __invoke(AsyncRoutedCommand $command): never
    {
        HandlerLog::record('failing:' . $command->value);

        throw new RuntimeException('handler down');
    }
}
