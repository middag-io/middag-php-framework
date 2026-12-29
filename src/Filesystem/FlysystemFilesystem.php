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

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Middag\Framework\Exception\MiddagConflictException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\Contract\OpenFileInterface;

/**
 * Flysystem-backed {@see FilesystemInterface} (requires `league/flysystem`,
 * see the composer `suggest`).
 *
 * Bridges the framework port onto any Flysystem adapter — local, in-memory,
 * S3, FTP, SFTP — so cloud/abstract storage plugs in without touching caller
 * code. Root confinement is delegated to Flysystem's path normalisation
 * (`PathTraversalDetected` on `..` breakout), matching the port's contract.
 *
 * Flysystem has no single step that refuses a taken path, so a write that does
 * not ask to replace is refused, unless the application accepts the risk for
 * this store. Whether a file is kept whole depends on the Flysystem adapter:
 * an object store shows it only when it is complete, and the local adapter
 * writes straight into the file.
 *
 * What was written is compared after it has its name, because Flysystem has no
 * step before that. A file that differs, or that cannot be read back, stays in its
 * place, and the exception says so: another writer may already have put its own
 * there, so only who called knows whether to remove it or to write again.
 *
 * An open file does not promise one version: the content and the size are two
 * calls to the store, and a file replaced meanwhile may give a size of one and
 * bytes of the other. It never gives more bytes than the size, and it fails
 * when there are fewer.
 *
 * @internal
 */
final readonly class FlysystemFilesystem implements FilesystemInterface
{
    /**
     * @param bool $acceptNotInOneStep accept that two writes of one new path at the same instant may lose one
     * @param bool $compareAfterWrite  read each file back from the store after it is written and compare its SHA-256
     *                                 with the contents that were given; one that differs is a {@see ContentsChangedException}. In a
     *                                 remote store it is one more download of the file, and false turns it off
     */
    public function __construct(
        private FilesystemOperator $flysystem,
        private bool $acceptNotInOneStep = false,
        private bool $compareAfterWrite = true,
    ) {}

    public function exists(string $path): bool
    {
        try {
            return $this->flysystem->fileExists($path);
        } catch (FilesystemException $filesystemException) {
            throw new MiddagInfrastructureException(sprintf('File "%s" could not be checked.', $path), $filesystemException->getCode(), previous: $filesystemException);
        }
    }

    public function read(string $path): string
    {
        try {
            if (!$this->flysystem->fileExists($path)) {
                throw new MiddagInfrastructureException(sprintf('File "%s" not found.', $path));
            }

            return $this->flysystem->read($path);
        } catch (FilesystemException $filesystemException) {
            throw new MiddagInfrastructureException(sprintf('File "%s" could not be read.', $path), $filesystemException->getCode(), previous: $filesystemException);
        }
    }

    public function open(string $path): OpenFileInterface
    {
        try {
            if (!$this->flysystem->fileExists($path)) {
                throw new MiddagInfrastructureException(sprintf('File "%s" not found.', $path));
            }

            $size = $this->flysystem->fileSize($path);

            return new StreamOpenFile($this->flysystem->readStream($path), $size);
        } catch (FilesystemException $filesystemException) {
            throw new MiddagInfrastructureException(sprintf('File "%s" could not be read.', $path), $filesystemException->getCode(), previous: $filesystemException);
        }
    }

    public function write(string $path, string $contents, bool $replace = false, ?string $sha256 = null): void
    {
        DigestMismatchException::check($contents, $sha256);

        if (!$replace && !$this->acceptNotInOneStep) {
            throw UnsafeStoreException::notInOneStep();
        }

        try {
            if (!$replace && $this->flysystem->fileExists($path)) {
                throw new MiddagConflictException('There is already a file with this name. Nothing was written.');
            }

            $this->flysystem->write($path, $contents);
        } catch (FilesystemException $filesystemException) {
            throw new MiddagInfrastructureException(sprintf('File "%s" could not be written.', $path), $filesystemException->getCode(), previous: $filesystemException);
        }

        if ($this->compareAfterWrite && !$this->holds($path, $contents)) {
            throw new ContentsChangedException(staysInPlace: true);
        }
    }

    public function delete(string $path): void
    {
        try {
            // Flysystem's delete is already idempotent for missing files,
            // matching the port's contract.
            $this->flysystem->delete($path);
        } catch (FilesystemException $filesystemException) {
            throw new MiddagInfrastructureException(sprintf('File "%s" could not be deleted.', $path), $filesystemException->getCode(), previous: $filesystemException);
        }
    }

    /**
     * Whether the store gives back what was written. The content is read, and the
     * digest is not asked of the store, which may tell the one it was given.
     */
    private function holds(string $path, string $contents): bool
    {
        try {
            $stream = $this->flysystem->readStream($path);
        } catch (FilesystemException $filesystemException) {
            throw new MiddagInfrastructureException(sprintf('File "%s" was written, and could not be read back to be compared. It stays in its place.', $path), $filesystemException->getCode(), previous: $filesystemException);
        }

        $digest = hash_init('sha256');
        hash_update_stream($digest, $stream);
        fclose($stream);

        return hash_equals(hash('sha256', $contents), hash_final($digest));
    }
}
