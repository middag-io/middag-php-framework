<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime\Fixture\EntityTypePass\Conflicting;

use Middag\Framework\Persistence\Attribute\EntityType;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\DependencyInjection\Attribute\WhenNot;

/**
 * A model with both `#[When]` and `#[WhenNot]`, which Symfony refuses on a service.
 *
 * @internal
 */
#[Exclude]
#[When('prod')]
#[WhenNot('dev')]
#[EntityType('conflicting')]
final class WhenAndWhenNotModel {}
