<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Serializer\Fixture;

use Middag\Framework\Bus\Contract\CommandInterface;

/**
 * A subtype of the contract that cannot be instantiated.
 *
 * @internal
 */
abstract class AbstractCommandType implements CommandInterface
{
    public function toPayload(): array
    {
        return [];
    }
}
