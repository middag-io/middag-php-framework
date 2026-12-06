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
 * Contract for auto-discovery service loaders.
 *
 * Implementations locate service classes and register them with the container
 * including autowiring metadata.
 *
 * The framework ships no implementation: a host product ships its own discovery
 * loader.
 *
 * @api
 */
interface ServiceLoaderInterface extends LoaderInterface {}
