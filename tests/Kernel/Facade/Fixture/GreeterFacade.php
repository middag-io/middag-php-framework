<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Facade\Fixture;

use Middag\Framework\Kernel\Facade\AbstractFacade;

/**
 * @internal
 */
final class GreeterFacade extends AbstractFacade
{
    public static function getFacadeAccessor(): string
    {
        return GreeterInterface::class;
    }
}
