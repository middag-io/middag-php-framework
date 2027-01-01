<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel;

use Middag\Framework\Kernel\Contract\HostComponentContextInterface;

/**
 * A static slot where an application may keep its
 * {@see HostComponentContextInterface}.
 *
 * Nothing in the libraries writes it or reads it, the standalone composition
 * included: an application that wants the slot calls {@see self::set()} once,
 * at its start, and {@see self::get()} returns what it stored, or null. It
 * serves a standalone application only, where one runs per process. The neutral
 * bridge between the adapters is {@see HostComponentContextInterface}, received
 * by injection.
 *
 * On a host (Moodle, WordPress) every plugin boots its own kernel, and several
 * plugins can share one request. A host plugin never reads this slot and
 * never writes it: it injects its own {@see HostComponentContextInterface}
 * through its own container, and a static host entry point takes the context
 * from the container of the plugin's own kernel.
 *
 * @api
 */
final class HostContext
{
    private static ?HostComponentContextInterface $context = null;

    private function __construct() {}

    /**
     * Store the context. The application calls it, once, at its start.
     */
    public static function set(HostComponentContextInterface $context): void
    {
        self::$context = $context;
    }

    /**
     * What the application stored, or null when it stored nothing.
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
