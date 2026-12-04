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

use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * `method` names a method the class does not have.
 *
 * @internal
 */
#[AsMessageHandler(handles: RecordCommand::class, method: 'nope')]
final class MissingMethodHandler
{
    public function __invoke(RecordCommand $command): void {}
}
