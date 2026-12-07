<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Fixture\TwoComponents;

use Middag\Framework\Kernel\Facade\AbstractFacade;

/**
 * The facade base of component A: its own slot.
 *
 * @internal
 */
abstract class ComponentAFacade extends AbstractFacade
{
    protected static function facadeSlot(): string
    {
        return self::class;
    }
}
