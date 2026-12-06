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

use Middag\Framework\Kernel\Module\AbstractModule;

/**
 * A module rooted in this directory, so its hook discovery finds ProbeHooks.
 *
 * @internal
 */
final class ProbeModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'probe';

    protected const HOOKS = [ProbeHooks::class];
}
