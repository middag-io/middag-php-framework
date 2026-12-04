<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\Discovery\src\Billing\Entity;

/**
 * Discovery fixture: an `Entity` directory below the top level is excluded
 * by default too.
 *
 * @internal
 */
final readonly class Invoice
{
    public function __construct(public int $id) {}
}
