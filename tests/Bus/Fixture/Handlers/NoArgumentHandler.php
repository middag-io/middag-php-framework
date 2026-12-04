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

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * No argument at all: the pass cannot tell what it handles.
 *
 * @internal
 */
#[AsMessageHandler]
final class NoArgumentHandler
{
    public function __invoke(): void {}
}
