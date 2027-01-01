<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Filesystem;

use InvalidArgumentException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\StreamOpenFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(StreamOpenFile::class)]
final class StreamOpenFileTest extends TestCase
{
    public function testAStreamThatCannotGoBackAllowsOneReadingFromAnyPlace(): void
    {
        $file = new StreamOpenFile($this->oneWay('0123456789'), 10);
        $pieces = $file->pieces(3, 4);

        try {
            $file->pieces();
            self::fail('The second reading was not refused at the call.');
        } catch (MiddagInfrastructureException $refusal) {
            self::assertStringContainsString('allows one reading', $refusal->getMessage());
        }

        self::assertSame('3456', implode('', [...$pieces]));
        $file->close();
    }

    public function testAStreamThatEndsBeforeItsSizeIsAFailure(): void
    {
        $file = new StreamOpenFile($this->oneWay('half'), 8);

        $this->expectException(MiddagInfrastructureException::class);
        $this->expectExceptionMessage('could not be read to its end');

        foreach ($file->pieces() as $piece) {
            self::assertSame('half', $piece);
        }
    }

    public function testAReadingStopsWhenTheFileIsClosed(): void
    {
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, str_repeat('x', 1_048_577));
        $file = new StreamOpenFile($stream, 1_048_577);

        $this->expectException(MiddagInfrastructureException::class);
        $this->expectExceptionMessage('was closed');

        foreach ($file->pieces() as $piece) {
            self::assertSame(1_048_576, strlen($piece));
            $file->close();
        }
    }

    public function testANegativeOffsetIsRefusedAtTheCall(): void
    {
        $file = new StreamOpenFile($this->oneWay('x'), 1);

        $this->expectException(InvalidArgumentException::class);
        $file->pieces(-1);
    }

    /**
     * A stream that cannot go back, as the one of a remote store.
     *
     * @return resource
     */
    private function oneWay(string $contents)
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        fwrite($pair[1], $contents);
        fclose($pair[1]);

        return $pair[0];
    }
}
