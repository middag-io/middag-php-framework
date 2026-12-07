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

/**
 * Test fixture: a subclass with no attribute of its own, inheriting the scopes
 * declared on its parent.
 *
 * @internal
 */
final class InheritedScopedGadget extends ListScopedGadget {}
