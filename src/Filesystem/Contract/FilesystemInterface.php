<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Filesystem\Contract;

use InvalidArgumentException;
use Middag\Framework\Exception\MiddagConflictException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\ContentsChangedException;
use Middag\Framework\Filesystem\DigestMismatchException;
use Middag\Framework\Filesystem\LocalFilesystem;
use Middag\Framework\Filesystem\UnsafeStoreException;

/**
 * Infrastructure port for file storage, so domain/use-case code reads and
 * writes through a thin contract instead of touching the host's disk layout.
 *
 * Paths are logical and relative to a storage root the implementation owns;
 * implementations MUST keep callers confined to that root (no `..` traversal).
 * A host adapter maps the same calls onto the platform's protected storage
 * (Moodle moodledata, WordPress wp-content/uploads), and a Flysystem-backed
 * impl can be bound for cloud/abstract targets (see the `league/flysystem`
 * suggest) — resolving the framework's "no secure upload location" gap.
 *
 * Default OSS impl: {@see LocalFilesystem} (a root-confined local directory).
 *
 * @api
 */
interface FilesystemInterface
{
    /**
     * True when a readable file exists at the logical path.
     */
    public function exists(string $path): bool;

    /**
     * Read the whole file.
     *
     * @throws MiddagInfrastructureException when the file is missing or unreadable
     */
    public function read(string $path): string;

    /**
     * Open the file for reading in pieces, for one that is too large to be
     * whole in memory or of which only a part is asked for.
     *
     * A missing file fails here, and not when its pieces are read. The caller
     * closes the object when it ends.
     *
     * @throws MiddagInfrastructureException when the file is missing or unreadable
     */
    public function open(string $path): OpenFileInterface;

    /**
     * Write the contents, creating intermediate directories as needed.
     *
     * A path that already has a file is refused, also with the same content,
     * unless `$replace` is true. The store refuses it in the same step that
     * writes, never with a check before the write, so of many writes of one
     * path at once exactly one is kept. A store with no such step refuses
     * every write that does not ask to replace.
     *
     * The file exists whole or does not exist: a write that stops halfway
     * leaves what was there. A store that cannot promise it refuses the write.
     *
     * An implementation may let the application accept each of the two risks,
     * by a declaration for that store that is off by default. With it, a path
     * seen as taken is still refused.
     *
     * With `$sha256`, the contents are checked before anything is written: they
     * are what arrived, and the digest is what the sender says that it sent.
     *
     * @param bool        $replace true to put the contents over the file that is there
     * @param null|string $sha256  the SHA-256 that the contents must have, in 64 hexadecimal digits; null checks nothing
     *
     * @throws DigestMismatchException       when the contents have another SHA-256
     * @throws InvalidArgumentException      when `$sha256` is not a SHA-256
     * @throws MiddagConflictException       when the path has a file and the call does not ask to replace it
     * @throws UnsafeStoreException          when the store cannot make one of the two promises
     * @throws ContentsChangedException      when the store compares, and gives back other contents
     * @throws MiddagInfrastructureException when the file cannot be written
     */
    public function write(string $path, string $contents, bool $replace = false, ?string $sha256 = null): void;

    /**
     * Remove the file. A missing file is not an error (idempotent delete).
     *
     * @throws MiddagInfrastructureException when an existing file cannot be removed
     */
    public function delete(string $path): void;
}
