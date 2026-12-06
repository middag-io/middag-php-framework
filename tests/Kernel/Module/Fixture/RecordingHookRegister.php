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
 * Concrete hook register that records the order in which register() drives
 * registerActions() then registerFilters().
 *
 * @internal
 */
final class RecordingHookRegister extends AbstractHookRegister
{
    /** @var list<string> */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$calls = [];
    }

    protected function registerActions(HookManagerInterface $hooks): void
    {
        self::$calls[] = 'actions';
    }

    protected function registerFilters(HookManagerInterface $hooks): void
    {
        self::$calls[] = 'filters';
    }
}
