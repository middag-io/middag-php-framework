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

/**
 * A model that declares its entity type with the attribute.
 *
 * @internal
 */
#[EntityType('article', label: 'Article')]
final class Article extends Model {}
