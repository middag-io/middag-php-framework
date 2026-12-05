<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Fixture\TwoProducts;

use Middag\Framework\Kernel\Facade\HookFacade;

/**
 * The hook facade of product B, in the product slot.
 *
 * @internal
 */
final class ProductBHookFacade extends HookFacade
{
    protected static function facadeSlot(): string
    {
        return ProductBFacade::class;
    }
}
