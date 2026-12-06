<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Contract;

/**
 * Contract for the hooks of a module.
 *
 * An implementation becomes a service through the discovery of the
 * composition (FW-022), and autoconfiguration tags it `middag.hook_register`.
 * At boot, the module that owns it calls register() through
 * AbstractModule::registerHooks(): the enabled module with the deepest
 * namespace that contains the class, once per boot. No directory is scanned.
 *
 * @api
 */
interface HookRegisterInterface
{
    /**
     * Entry point called by AbstractModule::registerHooks() during the boot phase.
     * Must register all actions and filters for the module.
     */
    public static function register(): void;
}
