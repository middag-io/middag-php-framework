<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime\Fixture\EntityTypePass;

use Middag\Framework\Persistence\Attribute\EntityType;

/**
 * A class excluded without the attribute, as a glob or #[When] leaves it.
 *
 * @internal
 */
#[EntityType('glob')]
final class GlobExcludedModel {}
