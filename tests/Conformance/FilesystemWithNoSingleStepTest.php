<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Middag\Framework\Filesystem\Conformance\FilesystemConformanceTestCase;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\FlysystemFilesystem;
use Symfony\Component\Filesystem\Filesystem as Disk;

/**
 * The filesystem kit run against a store with no single step that refuses a
 * taken path and does not keep the opened version: Flysystem, here over its
 * local adapter.
 *
 * @internal
 */
final class FilesystemWithNoSingleStepTest extends FilesystemConformanceTestCase
{
    private ?string $root = null;

    protected function tearDown(): void
    {
        if (null !== $this->root) {
            (new Disk())->remove($this->root);
            $this->root = null;
        }
    }

    protected function createFilesystem(): FilesystemInterface
    {
        return new FlysystemFilesystem($this->operator());
    }

    protected function createFilesystemThatAcceptsTheRisks(): FilesystemInterface
    {
        return new FlysystemFilesystem($this->operator(), acceptNotInOneStep: true);
    }

    protected function refusesATakenPathInOneStep(): bool
    {
        return false;
    }

    protected function keepsTheOpenedVersion(): bool
    {
        return false;
    }

    private function operator(): Filesystem
    {
        $this->root ??= sys_get_temp_dir() . '/mfw-kit-flysystem-' . bin2hex(random_bytes(6));

        return new Filesystem(new LocalFilesystemAdapter($this->root));
    }
}
