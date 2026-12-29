<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Filesystem;

use Middag\Framework\Exception\MiddagConflictException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\Contract\OpenFileInterface;

/**
 * Default OSS filesystem: a local directory confined to a configured root.
 *
 * Every logical path is resolved lexically against the root and rejected if it
 * escapes (no `..` traversal, no absolute-path breakout, no null bytes), so a
 * caller can never read or write outside the storage area. Standalone-friendly;
 * host adapters bind their own impl pointed at protected platform storage
 * (moodledata, wp-content) or a Flysystem-backed target.
 *
 * A write goes to a temporary file beside the target and takes its place at the
 * end, so one that stops halfway, on a full disk for example, leaves the file
 * that was there as it was, and a reader never sees half a file. A write that
 * does not ask to replace takes its place with a hard link, which the disk
 * itself refuses when the name is taken.
 *
 * Two places cannot promise that, and the write is refused there: a folder that
 * accepts no new file, and a disk with no hard links (FAT, and some network
 * shares). The application may accept each risk for this store, in the
 * constructor.
 *
 * An open file holds the version that was opened: a write puts another file in
 * its place and does not touch it. The exception is a folder that accepts no
 * new file, with that risk accepted, where the new contents go into the same
 * file.
 *
 * @api
 */
final readonly class LocalFilesystem implements FilesystemInterface
{
    /** The name of a temporary file of a write, which nobody else may use: it is removed. */
    private const string TEMPORARY = '/^\.write-[0-9a-f]{16}\.tmp$/D';

    private const int SWEEP_ONE_IN = 100;

    private const int ONE_DAY = 86_400;

    private string $root;

    /**
     * @param string $root               absolute directory all operations are confined to
     * @param bool   $acceptNotWhole     accept that, in a folder that accepts no new file, a write goes straight into
     *                                   the file that is there, and one that stops halfway leaves half of it
     * @param bool   $acceptNotInOneStep accept that, on a disk with no hard links, two writes of one new path at the
     *                                   same instant may lose one
     * @param bool   $compareAfterWrite  read each file back after it is written and compare its SHA-256 with the
     *                                   contents that were given; one that differs is a {@see ContentsChangedException}. It costs one
     *                                   more read of the file, and false turns it off
     */
    public function __construct(
        string $root,
        private bool $acceptNotWhole = false,
        private bool $acceptNotInOneStep = false,
        private bool $compareAfterWrite = true,
    ) {
        // Collapse redundant separators before storing: resolve() normalises
        // every path lexically, so a root carrying "//" (e.g. a base dir that
        // already ends in "/") would otherwise never match the prefix check
        // and reject every operation as escaping the root.
        $this->root = rtrim((string) preg_replace('#/+#', '/', $root), '/');
    }

    public function exists(string $path): bool
    {
        return is_file($this->resolve($path));
    }

    public function read(string $path): string
    {
        $resolved = $this->resolve($path);

        if (!is_file($resolved)) {
            throw new MiddagInfrastructureException(sprintf('File "%s" not found.', $path));
        }

        $contents = @file_get_contents($resolved);
        if ($contents === false) {
            throw new MiddagInfrastructureException(sprintf('File "%s" could not be read.', $path));
        }

        return $contents;
    }

    public function open(string $path): OpenFileInterface
    {
        $resolved = $this->resolve($path);

        if (!is_file($resolved)) {
            throw new MiddagInfrastructureException(sprintf('File "%s" not found.', $path));
        }

        $stream = @fopen($resolved, 'r');
        $state = $stream === false ? false : fstat($stream);

        if ($stream === false || $state === false) {
            throw new MiddagInfrastructureException(sprintf('File "%s" could not be read.', $path));
        }

        // The size is asked of the open file, so it is of the version that will be read.
        return new StreamOpenFile($stream, $state['size']);
    }

    public function write(string $path, string $contents, bool $replace = false, ?string $sha256 = null): void
    {
        DigestMismatchException::check($contents, $sha256);

        $resolved = $this->resolve($path);

        if (preg_match(self::TEMPORARY, basename($resolved)) === 1) {
            throw new MiddagInfrastructureException(sprintf('File "%s" could not be written: the name is the one of a temporary file of the store, which is removed after a day.', $path));
        }

        $directory = \dirname($resolved);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new MiddagInfrastructureException(sprintf('Directory for "%s" could not be created.', $path));
        }

        if (!$this->put($resolved, $contents, $replace)) {
            throw new MiddagInfrastructureException(sprintf('File "%s" could not be written.', $path));
        }
    }

    public function delete(string $path): void
    {
        $resolved = $this->resolve($path);

        if (!is_file($resolved)) {
            // Idempotent: deleting an absent file is a no-op.
            return;
        }

        if (!@unlink($resolved)) {
            throw new MiddagInfrastructureException(sprintf('File "%s" could not be deleted.', $path));
        }
    }

    /**
     * Write beside the target, and put the file in its place in one step: over
     * what is there when the call asks to replace, and only on a free name when
     * it does not. The step needs the same directory, and the temporary file is
     * removed in every end but the rename.
     *
     * @throws MiddagConflictException when the name is taken and the call does not ask to replace
     * @throws UnsafeStoreException    when the directory or the disk cannot promise a safe write
     */
    private function put(string $target, string $contents, bool $replace): bool
    {
        if (is_dir($target)) {
            return false;
        }

        if ($replace) {
            // A link keeps pointing to its file, which is the one replaced.
            $target = is_link($target) ? (realpath($target) ?: $target) : $target;

            // What a plain write refuses is still refused: a rename asks only for the directory.
            if (is_file($target) && !is_writable($target)) {
                return false;
            }
        }

        if (!is_writable(\dirname($target))) {
            return $this->putInPlace($target, $contents, $replace);
        }

        $this->sweepBeside($target);
        $temporary = $this->temporaryBeside($target);

        try {
            // A short write returns fewer bytes and no error.
            if (@file_put_contents($temporary, $contents) !== \strlen($contents)) {
                return false;
            }

            $this->assertArrived($temporary, $contents);

            if (!$replace) {
                return $this->takeFreeName($temporary, $target);
            }

            $mode = is_file($target) ? @fileperms($target) : false;

            return ($mode === false || @chmod($temporary, $mode & 0o7777)) && @rename($temporary, $target);
        } finally {
            @unlink($temporary);
        }
    }

    /**
     * Nothing can be created beside the target: the file itself is the only way
     * left, and a write that stops halfway leaves half of it.
     */
    private function putInPlace(string $target, string $contents, bool $replace): bool
    {
        if (!$this->acceptNotWhole) {
            throw UnsafeStoreException::notWhole();
        }

        if (!$replace) {
            $created = @fopen($target, 'x');

            if ($created === false) {
                return $this->refuseTaken($target);
            }

            fclose($created);
        }

        // Writing into a link with no file behind it would create its target.
        if (is_link($target) && !file_exists($target)) {
            return false;
        }

        if (@file_put_contents($target, $contents) !== \strlen($contents)) {
            return false;
        }

        $this->assertArrived($target, $contents);

        return true;
    }

    /**
     * The file holds what was given to write, unless the application turned the
     * comparison off. It proves what the system gives back to a read, which may
     * still come from its memory and not from the disk.
     *
     * @throws ContentsChangedException when it holds something else
     */
    private function assertArrived(string $path, string $contents): void
    {
        if ($this->compareAfterWrite && @hash_file('sha256', $path) !== hash('sha256', $contents)) {
            throw new ContentsChangedException();
        }
    }

    /**
     * Give the temporary file the name of the target, if the name is free. The
     * hard link is the step: the disk makes it or refuses it, so the reason is
     * looked for only after a refusal.
     */
    private function takeFreeName(string $temporary, string $target): bool
    {
        // Twice, because who held the name may have left between the refusal and the look.
        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            if ($this->link($temporary, $target)) {
                return true;
            }

            $this->refuseTaken($target);
        }

        if ($this->makesLinksBeside($temporary)) {
            // The disk has the step and refused this name for another reason, such as its length.
            return false;
        }

        if (!$this->acceptNotInOneStep) {
            throw UnsafeStoreException::notInOneStep();
        }

        return @rename($temporary, $target);
    }

    /**
     * @throws MiddagConflictException when something has the name of the target
     */
    private function refuseTaken(string $target): false
    {
        clearstatcache(true, $target);

        if (file_exists($target) || is_link($target)) {
            throw new MiddagConflictException('There is already a file with this name. Nothing was written.');
        }

        return false;
    }

    private function makesLinksBeside(string $temporary): bool
    {
        $probe = $this->temporaryBeside($temporary);
        $made = $this->link($temporary, $probe);

        if ($made) {
            @unlink($probe);
        }

        return $made;
    }

    private function link(string $from, string $to): bool
    {
        // A host may have the function disabled.
        return \function_exists('link') && @link($from, $to);
    }

    private function temporaryBeside(string $target): string
    {
        return sprintf('%s/.write-%s.tmp', \dirname($target), bin2hex(random_bytes(8)));
    }

    /**
     * A process that dies in the middle of a write leaves its temporary file. One
     * write in a hundred looks for the ones of more than a day in its own folder,
     * because the look reads the whole folder. Only a plain file with the exact
     * name that a write gives is removed.
     */
    private function sweepBeside(string $target): void
    {
        if (random_int(1, self::SWEEP_ONE_IN) !== 1) {
            return;
        }

        $folder = @opendir(\dirname($target));

        while ($folder !== false && ($name = readdir($folder)) !== false) {
            $left = \dirname($target) . '/' . $name;

            if (preg_match(self::TEMPORARY, $name) === 1 && !is_link($left) && is_file($left) && (int) @filemtime($left) < time() - self::ONE_DAY) {
                @unlink($left);
            }
        }

        if ($folder !== false) {
            closedir($folder);
        }
    }

    /**
     * Resolve a logical path to an absolute one confined to the root.
     *
     * Normalizes `.`/`..` segments lexically (so the target need not exist yet)
     * and rejects anything that would land outside the root, in the text or on
     * the disk.
     *
     * @throws MiddagInfrastructureException when the path escapes the root or holds a null byte
     */
    private function resolve(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw new MiddagInfrastructureException('Path contains a null byte.');
        }

        $segments = [];
        foreach (explode('/', $this->root . '/' . ltrim($path, '/')) as $segment) {
            if ($segment === '') {
                continue;
            }
            if ($segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);

                continue;
            }
            $segments[] = $segment;
        }

        $resolved = '/' . implode('/', $segments);

        if ($resolved !== $this->root && !str_starts_with($resolved, $this->root . '/')) {
            throw new MiddagInfrastructureException(sprintf('Path "%s" escapes the filesystem root.', $path));
        }

        $this->assertStaysInside($resolved, $path);

        return $resolved;
    }

    /**
     * Ask the disk where the deepest part of the path that exists leads. It is
     * compared with where the root leads, so a root that is itself a link to
     * another disk keeps working, and so does a link that stays inside.
     *
     * @throws MiddagInfrastructureException when a link leads out of the root, or nowhere
     */
    private function assertStaysInside(string $resolved, string $path): void
    {
        $current = $resolved;

        while ($current !== $this->root && !file_exists($current) && !is_link($current)) {
            $current = \dirname($current);
        }

        // With no root on the disk yet, there is nothing below it.
        $root = realpath($this->root === '' ? '/' : $this->root);

        if ($root === false) {
            return;
        }

        // A link with no file behind it, at the name itself, is a taken name:
        // no operation goes through it, and {@see self::putInPlace()} refuses it.
        if ($current === $resolved && is_link($current) && !file_exists($current)) {
            $current = \dirname($current);
        }

        $real = realpath($current);

        if ($real === false || ($real !== $root && !str_starts_with($real, rtrim($root, '/') . '/'))) {
            throw new MiddagInfrastructureException(sprintf('Path "%s" escapes the filesystem root.', $path));
        }
    }
}
