<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Cache\Internal;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function hash;
use function is_dir;
use function is_numeric;
use function mkdir;
use function random_bytes;
use function rename;
use function sprintf;
use function substr;
use function sys_get_temp_dir;
use function unlink;

/**
 * A small file that says until when a pool that failed is not asked, for the
 * other processes of the same server: without it each page of a site would wait
 * for the pool again.
 *
 * It is in the cache directory of the application, or in the temporary one of
 * the system, and never in the pool. A file that cannot be written or read
 * counts as none: each process then finds the failure on its own.
 *
 * @internal
 */
final readonly class FailureMark
{
    private string $file;

    public function __construct(?string $directory = null)
    {
        // The directory of this library tells apart two applications that share a temporary directory.
        $this->file = sprintf('%s/cache-pause-%s', $directory === null || $directory === '' ? sys_get_temp_dir() : $directory, substr(hash('sha256', __DIR__), 0, 16));
    }

    /**
     * Until when, as a Unix time, or null when no process said it.
     */
    public function read(): ?float
    {
        $until = @file_get_contents($this->file);

        return is_numeric($until) ? (float) $until : null;
    }

    public function write(float $until): void
    {
        $directory = dirname($this->file);

        if (!is_dir($directory)) {
            @mkdir($directory, 0o777, true);
        }

        // A new file with a name that nobody knows takes the place of the other,
        // so a link that somebody left there is not followed.
        $new = $this->file . '.' . bin2hex(random_bytes(8));

        if (@file_put_contents($new, sprintf('%.6F', $until)) === false || !@rename($new, $this->file)) {
            @unlink($new);
        }
    }
}
