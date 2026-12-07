<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Module;

use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HookRegisterInterface;

/**
 * Base class for module hook registration.
 *
 * A concrete register extends this class, overrides registerActions() and/or
 * registerFilters(), and is listed in its module's
 * {@see AbstractModule::HOOKS}. It receives the hook manager as an argument and
 * its own dependencies through its constructor, so it needs no facade.
 *
 * Usage:
 *
 *   final class ReportsHooks extends AbstractHookRegister
 *   {
 *       public function __construct(private readonly ReportIndex $index) {}
 *
 *       protected function registerActions(HookManagerInterface $hooks): void
 *       {
 *           $hooks->addAction('reports.saved', $this->index->refresh(...));
 *       }
 *   }
 *
 * register() calls registerActions() then registerFilters(), each with the
 * same hook manager; both are empty by default, so a register overrides only
 * what it needs. A register that needs another order overrides register().
 *
 * @api
 */
abstract class AbstractHookRegister implements HookRegisterInterface
{
    /**
     * Calls registerActions() and registerFilters() in sequence.
     * Override only if the registration order must differ.
     */
    public function register(HookManagerInterface $hooks): void
    {
        $this->registerActions($hooks);
        $this->registerFilters($hooks);
    }

    /**
     * Register action listeners for this module. Empty by default.
     */
    protected function registerActions(HookManagerInterface $hooks): void {}

    /**
     * Register filter listeners for this module. Empty by default.
     */
    protected function registerFilters(HookManagerInterface $hooks): void {}
}
