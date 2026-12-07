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

use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\OwnsModelSlot;

/**
 * Base model of component B: its own Model slot (FW-016).
 *
 * @internal
 */
abstract class ComponentBModel extends Model
{
    use OwnsModelSlot;
}
