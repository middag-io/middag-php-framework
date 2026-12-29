<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Log\App\src;

use Psr\Log\LoggerInterface;

/** What the service of the application writes in this step, and what came of it. */
final class Line
{
    /** @var list<string> the names that the product adds */
    public static array $names = [];

    /** @var list<string> the shapes that the product configures */
    public static array $shapes = [];

    /** The place where the log goes cannot be written. */
    public static bool $broken = false;

    public static string $level = '';

    public static string $message = '';

    /** @var array<array-key, mixed> */
    public static array $fields = [];

    public static ?string $request = null;

    public static string $file = '';

    public static string $written = '';

    public static bool $reached = false;

    public static bool $wentOn = false;

    public static function write(LoggerInterface $logger): void
    {
        self::$reached = true;
        self::$wentOn = false;

        try {
            $logger->log(self::$level, self::$message, self::$fields);
            self::$wentOn = true;
        } finally {
            // Only what this call wrote: later, the framework may write to the same file.
            clearstatcache();
            self::$written = is_file(self::$file) ? (string) file_get_contents(self::$file) : '';
        }
    }
}
