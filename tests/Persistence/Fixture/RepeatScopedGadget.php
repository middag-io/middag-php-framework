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
 * Test fixture: `#[ScopedBy]` repeated, one scope per attribute.
 *
 * @internal
 */
#[ScopedBy(TenantScope::class)]
#[ScopedBy(ActiveScope::class)]
final class RepeatScopedGadget extends Gadget {}
