<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime\Fixture\EntityTypePass\Duplicate;

use Middag\Framework\Persistence\Attribute\EntityType;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * An excluded class that reuses the key of the ServiceModel fixture.
 *
 * @internal
 */
#[Exclude]
#[EntityType('service')]
final class DuplicateModel {}
