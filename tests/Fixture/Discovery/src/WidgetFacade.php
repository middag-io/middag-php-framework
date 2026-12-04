<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\Discovery\src;

use Middag\Framework\Kernel\Facade\AbstractFacade;

/**
 * Discovery fixture: a facade is collected, never registered as a service.
 *
 * @internal
 */
final class WidgetFacade extends AbstractFacade
{
    public static function getFacadeAccessor(): string
    {
        return WidgetInterface::class;
    }
}
