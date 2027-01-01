<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Signal\App\src;

use Closure;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/** What the application of the case is, and what was seen inside it. */
final class Application
{
    /** @var null|Closure(HttpClientInterface): void puts the network of the test inside the client of the application */
    public static ?Closure $network = null;

    /** Whether the caller is a system that we trust. */
    public static bool $trusted = false;

    /** `nothing`, `nowhere` (a tool with no address), `somewhere` or `down`. */
    public static string $reports = 'somewhere';

    /** @var array<string, mixed> */
    public static array $step = [];

    /** @var array<string, null|string> */
    public static array $seen = [];

    /** @var list<Throwable> */
    public static array $reported = [];
}
