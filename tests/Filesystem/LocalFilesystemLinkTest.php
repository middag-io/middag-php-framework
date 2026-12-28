<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Filesystem;

use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\LocalFilesystem;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The class text: "a caller can never read or write outside the storage area".
 * Each test puts a link inside the root that points outside it. The class does
 * not create the link: the test does, as something else on the machine would.
 *
 * @internal
 */
#[CoversClass(LocalFilesystem::class)]
final class LocalFilesystemLinkTest extends TestCase
{
    private string $base;

    private string $root;

    private string $outside;

    protected function setUp(): void
    {
        $this->base = realpath(sys_get_temp_dir()) . '/lfs-' . bin2hex(random_bytes(4));
        $this->root = $this->base . '/root';
        $this->outside = $this->base . '/outside';
        mkdir($this->root, 0o775, true);
        mkdir($this->outside, 0o775, true);
        file_put_contents($this->outside . '/kept.txt', 'outside');
    }

    protected function tearDown(): void
    {
        $this->remove($this->base);
    }

    /**
     * The normal case, which passes today and has to go on passing: the whole
     * storage folder lives on another disk, and the root is a link to it.
     */
    #[Test]
    public function aRootThatIsItselfALinkKeepsWorking(): void
    {
        $linkedRoot = $this->base . '/storage';
        symlink($this->outside, $linkedRoot);

        $filesystem = new LocalFilesystem($linkedRoot);

        self::assertSame('outside', $filesystem->read('kept.txt'));

        $filesystem->write('reports/new.txt', 'written');
        self::assertTrue($filesystem->exists('reports/new.txt'));
        self::assertSame('written', file_get_contents($this->outside . '/reports/new.txt'));

        $filesystem->delete('reports/new.txt');
        self::assertFalse($filesystem->exists('reports/new.txt'));
    }

    /**
     * Also normal, and also passing today: a link inside the root whose target
     * is inside the root too.
     */
    #[Test]
    public function aLinkThatStaysInsideTheRootKeepsWorking(): void
    {
        mkdir($this->root . '/real');
        file_put_contents($this->root . '/real/a.txt', 'inside');
        symlink($this->root . '/real', $this->root . '/alias');
        symlink($this->root . '/real/a.txt', $this->root . '/a-link.txt');

        $filesystem = new LocalFilesystem($this->root);

        self::assertSame('inside', $filesystem->read('alias/a.txt'));

        $filesystem->write('a-link.txt', 'changed', replace: true);
        self::assertSame('changed', file_get_contents($this->root . '/real/a.txt'));
        self::assertTrue(is_link($this->root . '/a-link.txt'), 'The link was replaced by a file.');
    }

    #[Test]
    public function aLinkedDirectoryDoesNotLetAReadLeaveTheRoot(): void
    {
        symlink($this->outside, $this->root . '/dir');

        try {
            $read = (new LocalFilesystem($this->root))->read('dir/kept.txt');
        } catch (MiddagInfrastructureException) {
            $read = null;
        }

        self::assertNull($read, 'The file outside the root was read.');
    }

    #[Test]
    public function aLinkedDirectoryDoesNotLetAWriteLeaveTheRoot(): void
    {
        symlink($this->outside, $this->root . '/dir');

        try {
            (new LocalFilesystem($this->root))->write('dir/new.txt', 'written');
        } catch (MiddagInfrastructureException) {
        }

        self::assertFileDoesNotExist($this->outside . '/new.txt', 'A file was created outside the root.');
    }

    #[Test]
    public function aLinkedFileDoesNotLetAWriteLeaveTheRoot(): void
    {
        symlink($this->outside . '/kept.txt', $this->root . '/file.txt');

        try {
            (new LocalFilesystem($this->root))->write('file.txt', 'changed', replace: true);
        } catch (MiddagInfrastructureException) {
        }

        self::assertSame('outside', file_get_contents($this->outside . '/kept.txt'), 'The file outside the root was changed.');
    }

    #[Test]
    public function aLinkedDirectoryDoesNotLetADeleteLeaveTheRoot(): void
    {
        symlink($this->outside, $this->root . '/dir');

        try {
            (new LocalFilesystem($this->root))->delete('dir/kept.txt');
        } catch (MiddagInfrastructureException) {
        }

        self::assertFileExists($this->outside . '/kept.txt', 'The file outside the root was deleted.');
    }

    #[Test]
    public function aLinkWithNoFileBehindItNeverCreatesAFileOutside(): void
    {
        symlink($this->outside . '/new.txt', $this->root . '/link.txt');
        $filesystem = new LocalFilesystem($this->root);

        $filesystem->write('link.txt', 'written', replace: true);

        self::assertFileDoesNotExist($this->outside . '/new.txt');
        self::assertSame('written', $filesystem->read('link.txt'));
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            $this->remove($path . '/' . $entry);
        }

        rmdir($path);
    }
}
