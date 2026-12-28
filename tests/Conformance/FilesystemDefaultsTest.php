<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Closure;
use Middag\Framework\Filesystem\Conformance\FilesystemConformanceTestCase;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\LocalFilesystem;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The filesystem kit run against the standalone default, {@see LocalFilesystem},
 * over a temporary root.
 *
 * @internal
 */
final class FilesystemDefaultsTest extends FilesystemConformanceTestCase
{
    private ?string $root = null;

    protected function tearDown(): void
    {
        if (null !== $this->root) {
            (new Filesystem())->remove($this->root);
            $this->root = null;
        }
    }

    protected function createFilesystem(): FilesystemInterface
    {
        $this->root ??= sys_get_temp_dir() . '/mfw-kit-fs-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->root . '/root');

        return new LocalFilesystem($this->root . '/root');
    }

    protected function createFilesystemThatAcceptsTheRisks(): FilesystemInterface
    {
        $this->createFilesystem();

        return new LocalFilesystem($this->root . '/root', acceptNotWhole: true, acceptNotInOneStep: true);
    }

    protected function closeTheFolderOf(string $path): ?Closure
    {
        if (\function_exists('posix_getuid') && posix_getuid() === 0) {
            return null; // root writes in every folder
        }

        $folder = \dirname($this->root . '/root/' . $path);
        chmod($folder, 0o555);

        return static fn (): bool => chmod($folder, 0o775);
    }
}
