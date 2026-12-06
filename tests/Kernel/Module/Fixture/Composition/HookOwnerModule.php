<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Module\Fixture\Composition;

use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Tests\Fixtures\ModularApp\Modules\Alpha\AlphaHooks;

/**
 * A module that lists the hook register {@see AlphaHooks}.
 *
 * @internal
 */
final class HookOwnerModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'hook-owner';

    protected const HOOKS = [AlphaHooks::class];
}
