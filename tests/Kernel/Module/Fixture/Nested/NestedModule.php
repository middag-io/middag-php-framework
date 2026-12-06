<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Module\Fixture\Nested;

use Middag\Framework\Kernel\Module\AbstractModule;

/**
 * A module in a namespace below HookedModule's.
 *
 * @internal
 */
final class NestedModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'nested';

    protected const HOOKS = [NestedHooks::class];
}
