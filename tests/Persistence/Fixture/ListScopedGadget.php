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

use Middag\Framework\Persistence\Scope\ScopedBy;

/**
 * Test fixture: two scopes declared in the array form of `#[ScopedBy]`; not
 * final, so a subclass can prove the declaration is inherited.
 *
 * @internal
 */
#[ScopedBy([TenantScope::class, ActiveScope::class])]
class ListScopedGadget extends Gadget {}
