<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Contract\Fixture;

use Middag\Framework\Kernel\Facade\AbstractFacade;

/**
 * A second facade named `WidgetFacade`, in another namespace.
 *
 * @internal
 */
final class WidgetFacade extends AbstractFacade
{
    public static function getFacadeAccessor(): string
    {
        return 'acme.widget';
    }
}
