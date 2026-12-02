<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel;

use Middag\Framework\Kernel\Contract\HostComponentContextInterface;

/**
 * A static slot where the host bootstrap stores its
 * {@see HostComponentContextInterface}.
 *
 * The bootstrap calls {@see self::set()} once; {@see self::get()} returns what
 * it stored, or null when nothing was stored. No library reads this slot: the
 * neutral bridge between the adapters is {@see HostComponentContextInterface},
 * which adapters receive by injection. The slot only keeps the value for host
 * code that has no container at hand.
 *
 * It is one global slot per process. When several host components built on
 * these libraries share a process (several WordPress plugins in one request),
 * each would call {@see self::set()} and the last write wins, so such
 * components must not read the slot: each injects its own
 * {@see HostComponentContextInterface} through its own container.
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
