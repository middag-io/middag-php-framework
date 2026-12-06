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
 * Contract for module loaders.
 *
 * The framework ships `Kernel\Module\ModuleLoader` (FW-025); host products
 * ship their own loaders.
 *
 * @api
 */
interface ModuleLoaderInterface extends LoaderInterface
{
    /**
     * Return all module definitions discovered by the loader.
     *
     * Every row carries at least these five keys:
     *
     * - `class`: the FQCN of a class implementing {@see ModuleInterface};
     * - `slug`: the module identifier (its directory name);
     * - `group`: the grouping category;
     * - `priority`: the load order;
     * - `hidden`: whether the module is hidden.
     *
     * The shape is open: a row may carry more keys, which the framework neither
     * reads nor promises to pass on. A MINOR never adds a required key (that is
     * a MAJOR). The framework starts reading an extra key only by documenting
     * it as optional, with a default for a row that lacks it.
     *
     * @return array<int, array{
     *     class: class-string<ModuleInterface>,
     *     slug: string,
     *     group: string,
     *     priority: int,
     *     hidden: bool,
     *     ...
     * }>
     */
    public function getDefinitions(): array;
}
