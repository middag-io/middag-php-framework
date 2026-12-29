<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\Contract\OpenFileInterface;

/**
 * A filesystem that joins the path to the root and checks nothing, not even
 * whether the path is taken.
 *
 * @internal
 */
final readonly class UnconfinedFilesystem implements FilesystemInterface
{
    public function __construct(private string $root) {}

    public function exists(string $path): bool
    {
        return is_file($this->root . '/' . $path);
    }

    public function read(string $path): string
    {
        $contents = @file_get_contents($this->root . '/' . $path);

        if (false === $contents) {
            throw new MiddagInfrastructureException('not found');
        }

        return $contents;
    }

    public function open(string $path): OpenFileInterface
    {
        return new WholeOpenFile($this->root . '/' . $path);
    }

    public function write(string $path, string $contents, bool $replace = false, ?string $sha256 = null): void
    {
        $file = $this->root . '/' . $path;
        @mkdir(\dirname($file), 0o775, true);
        file_put_contents($file, $contents);
    }

    public function delete(string $path): void
    {
        @unlink($this->root . '/' . $path);
    }
}
