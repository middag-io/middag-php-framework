<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Fixture;

use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Persistence\Scope\ScopedBy;

/**
 * Test fixture: a gadget the tenant scope is declared on, with two local scopes.
 *
 * @internal
 */
#[ScopedBy(TenantScope::class)]
final class ScopedGadget extends Gadget
{
    public function scopeActive(ModelQuery $query): void
    {
        $query->where('active', 1);
    }

    /** A local scope with an `or`, to prove it cannot escape. */
    public function scopeNamedEither(ModelQuery $query, string $a, string $b): void
    {
        $query->where('name', $a)->orWhere('name', $b);
    }
}
