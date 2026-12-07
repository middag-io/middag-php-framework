<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Fixture\ForeignSlot;

use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\Framework\Tests\Kernel\Fixture\TwoComponents\ComponentAFacade;

/**
 * A hook facade on the slot of another component.
 *
 * @internal
 */
final class ForeignHookFacade extends HookFacade
{
    protected static function facadeSlot(): string
    {
        return ComponentAFacade::class;
    }
}
