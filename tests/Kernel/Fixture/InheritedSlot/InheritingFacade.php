<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Fixture\InheritedSlot;

use Middag\Framework\Tests\Kernel\Fixture\SlottedPlugin\SlottedFacade;

/**
 * A facade base that extends another plugin's base without declaring its
 * own slot: it inherits that plugin's slot.
 *
 * @internal
 */
abstract class InheritingFacade extends SlottedFacade {}
