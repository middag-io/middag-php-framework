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

use Middag\Framework\Kernel\Facade\HookFacade;

/**
 * The hook facade of component A, in the component slot.
 *
 * @internal
 */
final class ComponentAHookFacade extends HookFacade
{
    protected static function facadeSlot(): string
    {
        return ComponentAFacade::class;
    }
}
