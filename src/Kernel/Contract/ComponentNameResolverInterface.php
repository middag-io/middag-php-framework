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
 * Resolves the native component identifier that owns the running boot cycle.
 *
 * For Moodle adapters this maps to the host plugin frankenstyle (e.g.
 * `local_example`). For WordPress adapters it maps to the plugin slug.
 * The framework itself does not call this contract: a host adapter or a custom
 * {@see BootFailurePolicyInterface} implementation may use it to tell the classes
 * of the running component (native) from those of third-party modules.
 *
 * A host port (FW-024): the Moodle adapter implements it; the WordPress
 * implementation is owed before 2.0.0.
 *
 * @api
 */
interface ComponentNameResolverInterface
{
    /**
     * Returns the native host component identifier (frankenstyle / plugin slug).
     */
    public function nativeComponent(): string;
}
