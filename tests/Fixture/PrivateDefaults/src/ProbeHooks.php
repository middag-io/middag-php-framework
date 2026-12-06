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

use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HookRegisterInterface;

/**
 * A module hook register: private, reached through the hook locator.
 *
 * @internal
 */
final class ProbeHooks implements HookRegisterInterface
{
    public static int $calls = 0;

    public function register(HookManagerInterface $hooks): void
    {
        ++self::$calls;
    }
}
