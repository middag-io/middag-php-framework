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

use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToReadFile;
use Middag\Framework\Exception\MiddagConflictException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\ContentsChangedException;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\FlysystemFilesystem;
use Middag\Framework\Filesystem\UnsafeStoreException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(FlysystemFilesystem::class)]
final class FlysystemFilesystemTest extends TestCase
{
    private string $root;

    private FlysystemFilesystem $filesystem;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/middag-flysystem-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);

        $this->filesystem = new FlysystemFilesystem(
            new Filesystem(new LocalFilesystemAdapter($this->root)),
        );
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testImplementsThePort(): void
    {
        self::assertInstanceOf(FilesystemInterface::class, $this->filesystem);
    }

    public function testWriteReadRoundTrip(): void
    {
        $this->filesystem->write('nested/dir/file.txt', 'payload', replace: true);

        self::assertTrue($this->filesystem->exists('nested/dir/file.txt'));
        self::assertSame('payload', $this->filesystem->read('nested/dir/file.txt'));
    }

    public function testExistsIsFalseForMissingFile(): void
    {
        self::assertFalse($this->filesystem->exists('missing.txt'));
    }

    public function testReadMissingFileThrows(): void
    {
        $this->expectException(MiddagInfrastructureException::class);

        $this->filesystem->read('missing.txt');
    }

    public function testDeleteIsIdempotent(): void
    {
        $this->filesystem->write('a.txt', 'x', replace: true);
        $this->filesystem->delete('a.txt');
        $this->filesystem->delete('a.txt');

        self::assertFalse($this->filesystem->exists('a.txt'));
    }

    public function testTraversalIsRejected(): void
    {
        $this->expectException(MiddagInfrastructureException::class);

        $this->filesystem->read('../outside.txt');
    }

    public function testExistsWrapsAFlysystemException(): void
    {
        $filesystem = new FlysystemFilesystem($this->throwingOperator('fileExists'));

        $this->expectException(MiddagInfrastructureException::class);
        $this->expectExceptionMessage('could not be checked');
        $filesystem->exists('x.txt');
    }

    public function testOpenWrapsAFlysystemException(): void
    {
        $filesystem = new FlysystemFilesystem($this->throwingOperator('fileExists'));

        $this->expectException(MiddagInfrastructureException::class);
        $this->expectExceptionMessage('could not be read');
        $filesystem->open('x.txt');
    }

    public function testWriteWrapsAFlysystemException(): void
    {
        $filesystem = new FlysystemFilesystem($this->throwingOperator('write'));

        $this->expectException(MiddagInfrastructureException::class);
        $this->expectExceptionMessage('could not be written');
        $filesystem->write('x.txt', 'data', replace: true);
    }

    public function testAWriteThatDoesNotAskToReplaceIsRefusedUnlessTheRiskIsAccepted(): void
    {
        try {
            $this->filesystem->write('a/report.txt', 'first');
            self::fail('Expected UnsafeStoreException');
        } catch (UnsafeStoreException $refusal) {
            self::assertSame('store_not_in_one_step', $refusal->getErrorCode());
        }

        self::assertFalse($this->filesystem->exists('a/report.txt'));

        $accepting = new FlysystemFilesystem(new Filesystem(new LocalFilesystemAdapter($this->root)), acceptNotInOneStep: true);
        $accepting->write('a/report.txt', 'first');

        try {
            $accepting->write('a/report.txt', 'second');
            self::fail('Expected MiddagConflictException');
        } catch (MiddagConflictException $refusal) {
            self::assertSame(409, $refusal->getStatusCode());
        }

        self::assertSame('first', $this->filesystem->read('a/report.txt'));
    }

    public function testAWriteThatTheStoreChangedIsRefusedUnlessTurnedOff(): void
    {
        $changing = new Filesystem(new class($this->root) extends LocalFilesystemAdapter {
            public function write(string $path, string $contents, Config $config): void
            {
                parent::write($path, 'other', $config);
            }
        });
        $store = new FlysystemFilesystem($changing, acceptNotInOneStep: true);

        foreach (['new.txt' => false, 'replaced.txt' => true] as $path => $replace) {
            try {
                $store->write($path, 'given', $replace);
                self::fail('The store gives back other contents.');
            } catch (ContentsChangedException $refusal) {
                self::assertStringContainsString('stays in its place', $refusal->getMessage());
                self::assertSame('other', $store->read($path), 'It may be the file of another writer.');
            }
        }

        (new FlysystemFilesystem($changing, compareAfterWrite: false))->write('plain.txt', 'given', replace: true);
        self::assertTrue($store->exists('plain.txt'));
    }

    public function testAFileThatCannotBeReadBackIsSaidToBeInItsPlace(): void
    {
        $blind = new Filesystem(new class($this->root) extends LocalFilesystemAdapter {
            public function readStream(string $path): void
            {
                throw UnableToReadFile::fromLocation($path, 'write only');
            }
        });

        try {
            (new FlysystemFilesystem($blind, acceptNotInOneStep: true))->write('new.txt', 'given');
            self::fail('The file was not compared.');
        } catch (MiddagInfrastructureException $refusal) {
            self::assertStringContainsString('was written, and could not be read back', $refusal->getMessage());
        }

        self::assertSame('given', file_get_contents($this->root . '/new.txt'));
    }

    public function testDeleteWrapsAFlysystemException(): void
    {
        $filesystem = new FlysystemFilesystem($this->throwingOperator('delete'));

        $this->expectException(MiddagInfrastructureException::class);
        $this->expectExceptionMessage('could not be deleted');
        $filesystem->delete('x.txt');
    }

    /**
     * A Flysystem operator that throws a FilesystemException from $method,
     * exercising the port's error-wrapping catch blocks.
     */
    private function throwingOperator(string $method): FilesystemOperator
    {
        $failure = new class('flysystem failure') extends RuntimeException implements FilesystemException {};

        $operator = $this->createMock(FilesystemOperator::class);
        $operator->method($method)->willThrowException($failure);

        return $operator;
    }
}
