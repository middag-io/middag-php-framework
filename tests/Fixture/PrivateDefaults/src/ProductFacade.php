<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\PrivateDefaults\src;

use Middag\Framework\Kernel\Facade\AbstractFacade;

/**
 * A product facade over the private greeting.
 *
 * @method static string greet()
 *
 * @internal
 */
final class ProductFacade extends AbstractFacade
{
    public static function getFacadeAccessor(): string
    {
        return GreetingInterface::class;
    }
}
