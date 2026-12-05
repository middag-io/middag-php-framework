<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel;

use Middag\Framework\Kernel\Contract\HostComponentContextInterface;

/**
 * A static slot where the standalone composition stores its
 * {@see HostComponentContextInterface}.
 *
 * The slot serves the standalone runtime only, where one application runs per
 * process: the composition calls {@see self::set()} once and {@see self::get()}
 * returns what it stored, or null. No library reads it: the neutral bridge
 * between the adapters is {@see HostComponentContextInterface}, received by
 * injection.
 *
 * On a host (Moodle, WordPress) every product boots its own kernel, and several
 * products can share one request. A host product never reads this slot and
 * never writes it: it injects its own {@see HostComponentContextInterface}
 * through its own container, and a static host entry point takes the context
 * from the container of the product's own kernel.
 *
 * @api
 */
final class HostContext
{
    private static ?HostComponentContextInterface $context = null;

    private function __construct() {}

    /**
     * Register the host context. Called once by the host composition root during
     * bootstrap.
     */
    public static function set(HostComponentContextInterface $context): void
    {
        self::$context = $context;
    }

    /**
     * Resolve the registered host context, or null when no host has configured one.
     */
    public static function get(): ?HostComponentContextInterface
    {
        return self::$context;
    }

    /**
     * Clear the registered context (test isolation / re-boot).
     */
    public static function reset(): void
    {
        self::$context = null;
    }
}
