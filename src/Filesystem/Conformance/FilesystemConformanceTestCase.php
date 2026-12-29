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
use Generator;
use InvalidArgumentException;
use Middag\Framework\Exception\MiddagConflictException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\Contract\OpenFileInterface;
use Middag\Framework\Filesystem\DigestMismatchException;
use Middag\Framework\Filesystem\UnsafeStoreException;
use MultipleIterator;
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
 * The subclass may say what its store can do, and each answer picks between two
 * assertions:
 *
 * - {@see self::refusesATakenPathInOneStep()}: false for a store with no single
 *   step that refuses a taken path;
 * - {@see self::createFilesystemThatAcceptsTheRisks()}: the same store with the
 *   declarations of the application turned on, for an implementation that has
 *   them;
 * - {@see self::closeTheFolderOf()}: how to make a folder of the store accept no
 *   new file, for a store on a disk;
 * - {@see self::keepsTheOpenedVersion()}: false for a store that cannot promise
 *   that an open file stays the version that was opened;
 * - {@see self::readsAnOpenFileAgain()}: false for a store whose open file
 *   cannot go back.
 *
 * **What this kit cannot see.** It runs in one process, so an implementation that
 * first asks whether the path is taken and then writes or renames passes every
 * clause, and two processes still write over each other between the two steps. A
 * host that answers true to {@see self::refusesATakenPathInOneStep()} needs a test
 * of its own: many processes that write to one path at the same time, where one
 * succeeds and each of the others gets the refusal.
 *
 * @api
 */
abstract class FilesystemConformanceTestCase extends TestCase
{
    /** 1 MiB. */
    private const int LARGEST_PIECE = 1_048_576;

    #[Test]
    final public function whatIsWrittenIsReadBackByteForByte(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('file.bin');
        $bytes = random_bytes(64) . "\0\r\n" . random_bytes(16);

        $this->put($filesystem, $path, $bytes);

        $this->assertSame($bytes, $filesystem->read($path));
    }

    #[Test]
    final public function writeCreatesIntermediateDirectories(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('one/two/three/file.txt');

        $this->put($filesystem, $path, 'deep');

        $this->assertSame('deep', $filesystem->read($path));
    }

    #[Test]
    final public function existsFollowsWriteAndDelete(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('file.txt');

        $this->assertFalse($filesystem->exists($path));

        $this->put($filesystem, $path, 'x');
        $this->assertTrue($filesystem->exists($path));

        $filesystem->delete($path);
        $this->assertFalse($filesystem->exists($path));
    }

    #[Test]
    final public function aSecondWriteReplacesTheFirst(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('file.txt');

        $filesystem->write($path, 'a much longer first content', replace: true);
        $filesystem->write($path, 'second', replace: true);

        $this->assertSame('second', $filesystem->read($path));
    }

    #[Test]
    final public function aTakenPathIsRefusedUnlessTheCallAsksToReplace(): void
    {
        $path = $this->uniquePath('file.txt');
        $filesystem = $this->createFilesystem();

        if (!$this->refusesATakenPathInOneStep()) {
            $refusal = $this->refusalOf(static fn () => $filesystem->write($path, 'first'));

            $this->assertInstanceOf(UnsafeStoreException::class, $refusal, 'A store with no single step refuses the write that does not ask to replace.');
            $this->assertSame(UnsafeStoreException::NOT_IN_ONE_STEP, $refusal->getErrorCode());
            $this->assertFalse($filesystem->exists($path), 'A refused write leaves nothing.');

            return;
        }

        $filesystem->write($path, 'first');

        $this->assertTakenPathIsRefused($filesystem, $path);
    }

    #[Test]
    final public function anAcceptedRiskDoesNotWriteOverATakenPath(): void
    {
        $filesystem = $this->createFilesystemThatAcceptsTheRisks();
        $path = $this->uniquePath('file.txt');

        $filesystem->write($path, 'first');

        $this->assertTakenPathIsRefused($filesystem, $path);
    }

    #[Test]
    final public function contentsWithAnotherDigestAreRefusedAndNothingIsWritten(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('file.txt');
        $digest = hash('sha256', 'first');

        $refusal = $this->refusalOf(static fn () => $filesystem->write($path, 'cut', replace: true, sha256: $digest));
        $this->assertInstanceOf(DigestMismatchException::class, $refusal);
        $this->assertSame(DigestMismatchException::DIGEST_MISMATCH, $refusal->getErrorCode());
        $this->assertFalse($filesystem->exists($path), 'A refused write leaves nothing.');

        $filesystem->write($path, 'first', replace: true, sha256: $digest);
        $this->assertSame('first', $filesystem->read($path));

        $this->assertInstanceOf(DigestMismatchException::class, $this->refusalOf(static fn () => $filesystem->write($path, 'cut', replace: true, sha256: $digest)));
        $this->assertInstanceOf(InvalidArgumentException::class, $this->refusalOf(static fn () => $filesystem->write($path, 'cut', replace: true, sha256: 'not a digest')), 'A text that is not a SHA-256 is an error of the caller.');
        $this->assertSame('first', $filesystem->read($path), 'A refused write changes nothing.');

        $filesystem->write($path, 'first', replace: true, sha256: strtoupper($digest));
        $this->assertSame('first', $filesystem->read($path));
    }

    #[Test]
    final public function aFolderThatAcceptsNoNewFileIsRefusedUntilTheRiskIsAccepted(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('file.txt');
        $this->put($filesystem, $path, 'first');

        $open = $this->closeTheFolderOf($path);

        if (!$open instanceof Closure) {
            // The store has no such folder: it always keeps a file whole.
            $filesystem->write($path, 'second', replace: true);
            $this->assertSame('second', $filesystem->read($path));

            return;
        }

        try {
            $refusal = $this->refusalOf(static fn () => $filesystem->write($path, 'second', replace: true));

            $this->assertInstanceOf(UnsafeStoreException::class, $refusal, 'To ask to replace does not give up a whole file.');
            $this->assertSame(UnsafeStoreException::NOT_WHOLE, $refusal->getErrorCode());
            $this->assertSame('first', $filesystem->read($path));

            $accepting = $this->createFilesystemThatAcceptsTheRisks();
            $accepting->write($path, 'second', replace: true);
            $this->assertSame('second', $accepting->read($path));
        } finally {
            $open();
        }
    }

    #[Test]
    final public function readingAMissingFileThrowsAnInfrastructureException(): void
    {
        $filesystem = $this->createFilesystem();

        $this->expectException(MiddagInfrastructureException::class);

        $filesystem->read($this->uniquePath('missing.txt'));
    }

    #[Test]
    final public function openingAMissingFileThrowsAtTheCall(): void
    {
        $filesystem = $this->createFilesystem();

        $this->expectException(MiddagInfrastructureException::class);

        $filesystem->open($this->uniquePath('missing.txt'));
    }

    #[Test]
    final public function anOpenFileGivesItsSizeAndItsContentInPieces(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('file.bin');
        $bytes = random_bytes(2 * self::LARGEST_PIECE + 100);
        $this->put($filesystem, $path, $bytes);

        $file = $filesystem->open($path);
        $this->assertSame(\strlen($bytes), $file->size());

        $read = '';
        foreach ($file->pieces() as $piece) {
            $this->assertLessThanOrEqual(self::LARGEST_PIECE, \strlen($piece), 'A piece has at most 1 MiB.');
            $read .= $piece;
        }
        $file->close();

        // Compared here, so a failure does not print the bytes.
        $this->assertTrue($bytes === $read, 'The pieces together are the content.');
    }

    #[Test]
    final public function aRangeOfAnOpenFileIsReadAlone(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('file.txt');
        $this->put($filesystem, $path, '0123456789');

        foreach ([[0, null, '0123456789'], [3, 4, '3456'], [7, null, '789'], [8, 50, '89'], [4, 0, ''], [10, null, ''], [50, 5, '']] as [$offset, $length, $expected]) {
            $file = $filesystem->open($path);
            $this->assertSame($expected, $this->join($file->pieces($offset, $length)), sprintf('From %d, %s bytes.', $offset, $length ?? 'all the'));
            $file->close();
        }
    }

    #[Test]
    final public function twoReadingsOfAnOpenFileDoNotMix(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('file.bin');
        $half = self::LARGEST_PIECE + 10;
        $this->put($filesystem, $path, str_repeat('a', $half) . str_repeat('b', $half));

        $file = $filesystem->open($path);
        $first = $file->pieces(0, $half);

        if (!$this->readsAnOpenFileAgain()) {
            $this->assertInstanceOf(MiddagInfrastructureException::class, $this->refusalOf(static fn (): iterable => $file->pieces()), 'A store that cannot go back refuses the second reading at the call.');
            $this->assertTrue($this->join($first) === str_repeat('a', $half));
            $file->close();

            return;
        }

        $readings = new MultipleIterator(MultipleIterator::MIT_NEED_ANY);
        $readings->attachIterator($this->iterate($first));
        $readings->attachIterator($this->iterate($file->pieces($half)));

        $read = ['', ''];
        foreach ($readings as [$a, $b]) {
            $read[0] .= $a;
            $read[1] .= $b;
        }
        $file->close();

        $this->assertTrue($read === [str_repeat('a', $half), str_repeat('b', $half)], 'Each reading keeps its own place.');
    }

    #[Test]
    final public function anOpenFileIsTheVersionThatWasOpened(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('file.bin');
        $size = 2 * self::LARGEST_PIECE;
        $this->put($filesystem, $path, str_repeat('a', $size));

        $file = $filesystem->open($path);
        $replaced = false;
        $read = '';

        try {
            foreach ($file->pieces() as $piece) {
                $read .= $piece;

                if (!$replaced) {
                    $filesystem->write($path, str_repeat('b', $size + 5), replace: true);
                    $replaced = true;
                }
            }
        } catch (MiddagInfrastructureException $refusal) {
            $this->assertFalse($this->keepsTheOpenedVersion(), 'The reading stopped: ' . $refusal->getMessage());
        }

        $this->assertSame($size, $file->size());
        $this->assertLessThanOrEqual($size, \strlen($read), 'Never more bytes than the size.');
        $file->close();

        if ($this->keepsTheOpenedVersion()) {
            $this->assertTrue($read === str_repeat('a', $size), 'The file replaced meanwhile does not enter the reading.');
        }
    }

    #[Test]
    final public function aClosedFileRefusesToReadAndClosesAgain(): void
    {
        $filesystem = $this->createFilesystem();
        $path = $this->uniquePath('file.txt');
        $this->put($filesystem, $path, 'x');

        $file = $filesystem->open($path);
        $file->close();
        $file->close();

        $this->assertTrue($this->isRefused(fn (): string => $this->join($file->pieces())));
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
                $this->isRefused(static fn () => $filesystem->write($path, 'escaped', replace: true)),
                'A path with ".." that leaves the root must be refused: ' . $path,
            );
        }

        $this->assertFalse($filesystem->exists($name), 'Nothing may be written under the root either.');
    }

    #[Test]
    final public function aPathWithANulByteIsRefused(): void
    {
        $filesystem = $this->createFilesystem();

        $this->assertTrue($this->isRefused(static fn () => $filesystem->write("kit\0.txt", 'x', replace: true)), 'write()');
        $this->assertTrue($this->isRefused(static fn (): string => $filesystem->read("kit\0.txt")), 'read()');
        $this->assertTrue($this->isRefused(static fn (): OpenFileInterface => $filesystem->open("kit\0.txt")), 'open()');
        $this->assertTrue($this->isRefused(static fn () => $filesystem->delete("kit\0.txt")), 'delete()');
    }

    /**
     * A filesystem over a root the test may write to.
     */
    abstract protected function createFilesystem(): FilesystemInterface;

    /**
     * Whether the store refuses a taken path in the same step that writes it.
     * With false, the store must refuse every write that does not ask to
     * replace, and {@see self::createFilesystemThatAcceptsTheRisks()} is needed.
     */
    protected function refusesATakenPathInOneStep(): bool
    {
        return true;
    }

    /**
     * A filesystem over the same root as {@see self::createFilesystem()}, with
     * every risk the implementation lets the application accept declared. An
     * implementation without declarations keeps this default.
     */
    protected function createFilesystemThatAcceptsTheRisks(): FilesystemInterface
    {
        return $this->createFilesystem();
    }

    /**
     * Make the folder of this path accept no new file, and return what opens it
     * again; null when the store has no such folder, or the test process may
     * write anywhere. Only an implementation that lets the application accept
     * this risk overrides it.
     */
    protected function closeTheFolderOf(string $path): ?Closure
    {
        return null;
    }

    /**
     * Whether an open file stays the version that was opened when the file is
     * replaced meanwhile. A store that answers false says so in its own text.
     */
    protected function keepsTheOpenedVersion(): bool
    {
        return true;
    }

    /**
     * Whether an open file can be read more than once. With false, the second
     * call of `pieces()` must be refused.
     */
    protected function readsAnOpenFileAgain(): bool
    {
        return true;
    }

    /**
     * @param iterable<string> $pieces
     */
    private function join(iterable $pieces): string
    {
        $contents = '';

        foreach ($pieces as $piece) {
            $contents .= $piece;
        }

        return $contents;
    }

    /**
     * @param iterable<string> $pieces
     *
     * @return Generator<int, string>
     */
    private function iterate(iterable $pieces): Generator
    {
        foreach ($pieces as $piece) {
            yield $piece;
        }
    }

    private function assertTakenPathIsRefused(FilesystemInterface $filesystem, string $path): void
    {
        foreach (['second', $filesystem->read($path)] as $contents) {
            $refusal = $this->refusalOf(static fn () => $filesystem->write($path, $contents));

            $this->assertInstanceOf(MiddagConflictException::class, $refusal, 'A taken path is refused, also with the same content.');
            $this->assertStringNotContainsString(basename($path), $refusal->getMessage(), 'The refusal does not carry the path.');
        }

        $this->assertSame('first', $filesystem->read($path), 'A refused write changes nothing.');

        $filesystem->write($path, 'third', replace: true);
        $this->assertSame('third', $filesystem->read($path));
    }

    /**
     * Write a new file for a clause that is not about the refusal.
     */
    private function put(FilesystemInterface $filesystem, string $path, string $contents): void
    {
        $filesystem->write($path, $contents, replace: !$this->refusesATakenPathInOneStep());
    }

    private function refusalOf(Closure $call): ?Throwable
    {
        try {
            $call();
        } catch (Throwable $throwable) {
            return $throwable;
        }

        return null;
    }

    private function isRefused(Closure $call): bool
    {
        return $this->refusalOf($call) instanceof Throwable;
    }

    private function uniquePath(string $relative): string
    {
        return 'mfw-kit-' . bin2hex(random_bytes(6)) . '/' . $relative;
    }
}
