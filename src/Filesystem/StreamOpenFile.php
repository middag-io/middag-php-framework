<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Filesystem;

use Generator;
use InvalidArgumentException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\Contract\OpenFileInterface;

/**
 * An open file over a PHP stream: the handle of a local file, or the stream of
 * a remote store.
 *
 * A stream that cannot go back allows one call of `pieces()` and refuses the
 * second at the call.
 *
 * @internal
 */
final class StreamOpenFile implements OpenFileInterface
{
    private const int PIECE = 1_048_576;

    private readonly bool $goesBack;

    private bool $started = false;

    /**
     * @param resource $stream open for reading, at its first byte
     * @param int      $size   the size of the version the stream reads
     */
    public function __construct(
        private $stream,
        private readonly int $size,
    ) {
        $this->goesBack = stream_get_meta_data($stream)['seekable'] && @fseek($stream, 0) === 0;
    }

    public function size(): int
    {
        return $this->size;
    }

    public function pieces(int $offset = 0, ?int $length = null): iterable
    {
        if ($offset < 0 || ($length !== null && $length < 0)) {
            throw new InvalidArgumentException('The offset and the length of a reading cannot be negative.');
        }

        $this->refuseClosed();

        if (!$this->goesBack && $this->started) {
            throw new MiddagInfrastructureException('The store of this file allows one reading. Open the file again to read it again.');
        }

        $this->started = true;
        $left = max(0, $this->size - $offset);

        return $this->read($offset, min($length ?? $left, $left));
    }

    public function close(): void
    {
        if (\is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    /**
     * @return Generator<int, string>
     */
    private function read(int $offset, int $left): Generator
    {
        if (!$this->goesBack && $left > 0) {
            $this->skip($offset);
        }

        while ($left > 0) {
            $this->refuseClosed();

            // Another reading may have moved the stream since the last piece.
            if ($this->goesBack && @fseek($this->stream, $offset) !== 0) {
                throw $this->endedEarly();
            }

            $piece = $this->next($left);
            $offset += \strlen($piece);
            $left -= \strlen($piece);

            yield $piece;
        }
    }

    private function skip(int $bytes): void
    {
        $this->refuseClosed();

        while ($bytes > 0) {
            $bytes -= \strlen($this->next($bytes));
        }
    }

    /**
     * The next bytes of the stream, at most one piece and never none.
     */
    private function next(int $wanted): string
    {
        $piece = @fread($this->stream, max(1, min(self::PIECE, $wanted)));

        // A file cut short in place, or a connection that was lost: to stop here would hand out half of it as the whole.
        return $piece === false || $piece === '' ? throw $this->endedEarly() : $piece;
    }

    private function refuseClosed(): void
    {
        if (!\is_resource($this->stream)) {
            throw new MiddagInfrastructureException('The file was closed and cannot be read.');
        }
    }

    private function endedEarly(): MiddagInfrastructureException
    {
        return new MiddagInfrastructureException('The file could not be read to its end.');
    }
}
