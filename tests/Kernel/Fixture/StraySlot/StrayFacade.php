<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Fixture\StraySlot;

use Middag\Framework\Kernel\Facade\AbstractFacade;

/**
 * A facade that keeps the default slot: it does not declare facadeSlot().
 *
 * @internal
 */
final class StrayFacade extends AbstractFacade
{
    public static function getFacadeAccessor(): string
    {
        return 'stray';
    }
}
