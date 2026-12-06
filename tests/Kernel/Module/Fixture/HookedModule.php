<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Module\Fixture;

use Middag\Framework\Kernel\Module\AbstractModule;

/**
 * A module that lists two hook registers.
 *
 * @internal
 */
final class HookedModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'hooked';

    protected const HOOKS = [RecordingHooks::class, PingHooks::class];
}
