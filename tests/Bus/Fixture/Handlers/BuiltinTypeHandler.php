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
 * The first argument has no class type: the pass refuses it.
 *
 * @internal
 */
#[AsMessageHandler]
final class BuiltinTypeHandler
{
    public function __invoke(string $message): void {}
}
