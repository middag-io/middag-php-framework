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
 * Contract for facade discovery loaders.
 *
 * Implementations scan namespaces to register facade definitions discovered
 * during kernel bootstrap, and hand them to the kernel passes as the list of
 * facade classes.
 *
 * Public and documented, but its shape waits on a second implementation: it may
 * change in an incompatible way in a MINOR release (see API-STABILITY.md,
 * "Experimental types").
 *
 * @experimental
 */
interface FacadeLoaderInterface extends LoaderInterface
{
    /**
     * The facade classes the host found, by short name. A host passes the
     * values to `KernelPasses::register()` before the compile.
     *
     * @return array<string, class-string<FacadeInterface>>
     */
    public function getDefinitions(): array;
}
