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

use LogicException;

/**
 * Contract for facade discovery loaders.
 *
 * Implementations scan namespaces to register facade definitions discovered
 * during kernel bootstrap, and hand them to the kernel passes as the list of
 * facade classes.
 *
 * Both the Moodle and the WordPress adapters implement it (FW-024, host port).
 *
 * @api
 */
interface FacadeLoaderInterface extends LoaderInterface
{
    /**
     * The facade classes the host found, by short name. A host passes the
     * values to `KernelPasses::register()` before the compile.
     *
     * Each short name maps to one class. The key is the class's unqualified
     * name as declared (`ReflectionClass::getShortName()`), and keys compare
     * byte for byte. Two different facade classes with the same key are
     * refused with an exception that names both: an implementation never keeps
     * one of them in silence, since the facade a product reaches would then
     * depend on discovery order. The same class found twice is not a
     * collision. The check runs when this method runs, before a host passes the
     * result to `KernelPasses::register()`.
     *
     * @return array<string, class-string<FacadeInterface>>
     *
     * @throws LogicException when two facade classes share a short name
     */
    public function getDefinitions(): array;
}
