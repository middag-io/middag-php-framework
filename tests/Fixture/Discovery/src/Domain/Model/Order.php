<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\Discovery\src\Domain\Model;

/**
 * Discovery fixture: `Domain/Model` is excluded by default.
 *
 * @internal
 */
final readonly class Order
{
    public function __construct(public int $id) {}
}
