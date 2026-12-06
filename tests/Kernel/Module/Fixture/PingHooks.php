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

use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Module\AbstractHookRegister;

/**
 * A hook register that adds an action on the hook manager it receives.
 *
 * @internal
 */
final class PingHooks extends AbstractHookRegister
{
    /** @var list<string> */
    public static array $heard = [];

    protected function registerActions(HookManagerInterface $hooks): void
    {
        $hooks->addAction('fixture.ping', static function (string $value): void {
            self::$heard[] = $value;
        });
    }
}
