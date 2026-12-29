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

    public static function start(string $projectDir, mixed ...$options): RunningApplication
    {
        return self::$host instanceof Closure
            ? (self::$host)($projectDir, $options)
            : new StandaloneApplication(StandaloneApp::create($projectDir, ...$options));
    }
}
