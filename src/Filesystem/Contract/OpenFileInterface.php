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

/**
 * One file, open for reading in pieces.
 *
 * The size and the pieces are of one version of the file, the one that was
 * opened, also when the file is replaced meanwhile. A store that cannot
 * promise that says so in its own text.
 *
 * @api
 */
interface OpenFileInterface
{
    /**
     * The size of the opened version, in bytes.
     */
    public function size(): int;

    /**
     * The content, in pieces of at most 1 MiB each, so memory does not grow
     * with the file.
     *
     * Each call reads its own range: two readings that alternate do not mix.
     * A store whose content cannot go back allows one reading and refuses the
     * second. Past the end there are no pieces.
     *
     * @param int      $offset first byte to read, from 0
     * @param null|int $length how many bytes to read; null reads to the end
     *
     * @return iterable<string>
     */
    public function pieces(int $offset = 0, ?int $length = null): iterable;

    /**
     * Release the file. After it, the object refuses to read; a second call
     * does nothing.
     */
    public function close(): void;
}
