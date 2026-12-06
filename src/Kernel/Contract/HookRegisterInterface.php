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

use Middag\Framework\Kernel\Module\AbstractModule;

/**
 * Contract for the hooks of a module.
 *
 * An implementation is a private service like the rest: the discovery of the
 * composition registers it (FW-022), autowiring builds it with its
 * constructor dependencies, and autoconfiguration tags it
 * `middag.hook_register`, so module boot reaches it through the hook locator.
 * The binding to a module is explicit: the module lists the class in
 * {@see AbstractModule::HOOKS}, and
 * AbstractModule::registerHooks() calls register() once per boot, with the
 * container's hook manager. The namespace of the class plays no part.
 *
 * @api
 */
interface HookRegisterInterface
{
    /**
     * Register the actions and filters of the module on the given hook manager.
     * Called once per boot by the module that lists this class.
     */
    public function register(HookManagerInterface $hooks): void;
}
