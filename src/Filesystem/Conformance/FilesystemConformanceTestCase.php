<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Filesystem\Conformance;

use Closure;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The filesystem conformance kit (FW-024): every host that stores files
 * through its own {@see FilesystemInterface} extends this class and supplies a
 * filesystem over a root the test may write to.
 *
 * A clause uses a unique random directory under the root, so it never relies
 * on an empty root.
 *
 * @api
 */
abstract class FilesystemConformanceTestCase extends TestCase
{
    #[Test]
    final public function whatIsWrittenIsReadBackByteForByte(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('file.bin');
        $bytes = random_bytes(64) . "\0\r\n" . random_bytes(16);

        $filesystem->write($path, $bytes);

        $this->assertSame($bytes, $filesystem->read($path));
    }

    #[Test]
    final public function writeCreatesIntermediateDirectories(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('one/two/three/file.txt');

        $filesystem->write($path, 'deep');

        $this->assertSame('deep', $filesystem->read($path));
    }

    #[Test]
    final public function existsFollowsWriteAndDelete(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('file.txt');

        $this->assertFalse($filesystem->exists($path));

        $filesystem->write($path, 'x');
        $this->assertTrue($filesystem->exists($path));

        $filesystem->delete($path);
        $this->assertFalse($filesystem->exists($path));
    }

    #[Test]
    final public function aSecondWriteReplacesTheFirst(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('file.txt');

        $filesystem->write($path, 'a much longer first content');
        $filesystem->write($path, 'second');

        $this->assertSame('second', $filesystem->read($path));
    }

    #[Test]
    final public function readingAMissingFileThrowsAnInfrastructureException(): void
    {
        $filesystem = $this->createFilesystem();

        $this->expectException(MiddagInfrastructureException::class);

        $filesystem->read($this->uniquePath('missing.txt'));
    }

    #[Test]
    final public function deletingAMissingFileDoesNotThrow(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('missing.txt');

        $filesystem->delete($path);

        $this->assertFalse($filesystem->exists($path));
    }

    #[Test]
    final public function aPathThatClimbsOutOfTheRootIsRefusedAndNothingIsWritten(): void
    {
        $filesystem = $this->createFilesystem();
        $name = 'mfw-kit-escape-' . bin2hex(random_bytes(6)) . '.txt';

        foreach (['../' . $name, 'inside/../../' . $name] as $path) {
            $this->assertTrue(
                $this->isRefused(static fn () => $filesystem->write($path, 'escaped')),
                'A path with ".." that leaves the root must be refused: ' . $path,
            );
        }

        $this->assertFalse($filesystem->exists($name), 'Nothing may be written under the root either.');
    }

    #[Test]
    final public function aPathWithANulByteIsRefused(): void
    {
        $filesystem = $this->createFilesystem();

        $this->assertTrue($this->isRefused(static fn () => $filesystem->write("kit\0.txt", 'x')), 'write()');
        $this->assertTrue($this->isRefused(static fn (): string => $filesystem->read("kit\0.txt")), 'read()');
        $this->assertTrue($this->isRefused(static fn () => $filesystem->delete("kit\0.txt")), 'delete()');
    }

    /**
     * A filesystem over a root the test may write to.
     */
    abstract protected function createFilesystem(): FilesystemInterface;

    private function isRefused(Closure $call): bool
    {
        try {
            $call();
        } catch (Throwable) {
            return true;
        }

        return false;
    }

    private function uniquePath(string $relative): string
    {
        return 'mfw-kit-' . bin2hex(random_bytes(6)) . '/' . $relative;
    }
}
