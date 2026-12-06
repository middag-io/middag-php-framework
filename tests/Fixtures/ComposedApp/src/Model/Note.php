<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ComposedApp\src\Model;

use Middag\Framework\Persistence\Attribute\EntityType;
use Middag\Framework\Persistence\Model;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A model kept out of the container with `#[Exclude]` that still declares
 * its entity type.
 *
 * @internal
 */
#[Exclude]
#[EntityType('note', label: 'Note')]
final class Note extends Model {}
