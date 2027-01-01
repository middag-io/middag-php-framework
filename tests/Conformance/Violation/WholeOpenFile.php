<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Filesystem\Contract\OpenFileInterface;

/**
 * An open file that opens nothing: it reads the path again, whole, each time,
 * and knows neither a range nor a close.
 *
 * @internal
 */
final readonly class WholeOpenFile implements OpenFileInterface
{
    public function __construct(private string $file) {}

    public function size(): int
    {
        return (int) @filesize($this->file);
    }

    public function pieces(int $offset = 0, ?int $length = null): iterable
    {
        yield (string) @file_get_contents($this->file);
    }

    public function close(): void {}
}
