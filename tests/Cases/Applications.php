<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases;

use Closure;
use Middag\Framework\Runtime\StandaloneApp;

/**
 * Starts the application of a set. The options are the ones of
 * {@see StandaloneApp::create()}; a program that runs the cases inside a host
 * says in {@see self::$host} how that host starts it.
 */
final class Applications
{
    /** @var null|Closure(string, array<string, mixed>): RunningApplication */
    public static ?Closure $host = null;

    /** @var array<string, string> the file that a host starts, by the name of the set, in the place of the one of this library */
    public static array $processes = [];

    /**
     * What a set starts in a process of its own, where {@see self::$host} does not
     * reach: `server.php` of `access` and of `start`, and `console.php`. The file of
     * a host takes the same arguments and the same variables, and loads the host.
     */
    public static function process(string $set, string $file): string
    {
        return self::$processes[$set] ?? $file;
    }

    public static function start(string $projectDir, mixed ...$options): RunningApplication
    {
        return self::$host instanceof Closure
            ? (self::$host)($projectDir, $options)
            : new StandaloneApplication(StandaloneApp::create($projectDir, ...$options));
    }
}
