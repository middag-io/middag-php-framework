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
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * An excluded class with an entity type, kept to the prod environment.
 *
 * @internal
 */
#[Exclude]
#[When('prod')]
#[EntityType('prodonly')]
final class ProdOnlyModel {}
