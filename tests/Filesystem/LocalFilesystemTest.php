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

use Closure;
use Middag\Framework\Exception\MiddagConflictException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Filesystem\LocalFilesystem;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(LocalFilesystem::class)]
final class LocalFilesystemTest extends TestCase
{
    private string $root;

    private LocalFilesystem $fs;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/middag-fs-' . uniqid('', true);
        mkdir($this->root, 0o775, true);
        $this->fs = new LocalFilesystem($this->root);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testWriteThenReadRoundtrip(): void
    {
        self::assertInstanceOf(FilesystemInterface::class, $this->fs);

        $this->fs->write('note.txt', 'hello');

        self::assertSame('hello', $this->fs->read('note.txt'));
    }

    public function testExistsReflectsState(): void
    {
        self::assertFalse($this->fs->exists('missing.txt'));

        $this->fs->write('present.txt', 'x');

        self::assertTrue($this->fs->exists('present.txt'));
    }

    public function testRootWithRedundantInternalSeparatorIsNormalized(): void
    {
        // A redundant internal separator in the root — e.g. when the caller's
        // base dir already ends in "/", as some sys_get_temp_dir() values do —
        // must be normalized so lexical path confinement does not reject every
        // path as escaping the root.
        $child = $this->root . '/child';
        mkdir($child, 0o775, true);

        $fs = new LocalFilesystem($this->root . '//child');
        $fs->write('note.txt', 'hi');

        self::assertSame('hi', $fs->read('note.txt'));
        self::assertTrue($fs->exists('note.txt'));
    }

    public function testWriteCreatesNestedDirectories(): void
    {
        $this->fs->write('a/b/c.txt', 'deep');

        self::assertSame('deep', $this->fs->read('a/b/c.txt'));
    }

    public function testReadMissingThrows(): void
    {
        $this->expectException(MiddagInfrastructureException::class);

        $this->fs->read('does-not-exist.txt');
    }

    public function testDeleteRemovesFile(): void
    {
        $this->fs->write('temp.txt', 'x');
        $this->fs->delete('temp.txt');

        self::assertFalse($this->fs->exists('temp.txt'));
    }

    public function testDeleteMissingIsNoop(): void
    {
        $this->fs->delete('never-existed.txt');

        self::assertFalse($this->fs->exists('never-existed.txt'));
    }

    public function testTraversalOutsideRootIsBlockedOnWrite(): void
    {
        $this->expectException(MiddagInfrastructureException::class);

        $this->fs->write('../escape.txt', 'should not land outside root');
    }

    public function testTraversalOutsideRootIsBlockedOnRead(): void
    {
        // A file that exists next to the root, so only the root check can refuse the read.
        $outside = $this->root . '-outside';
        mkdir($outside);
        file_put_contents($outside . '/secret.txt', 'secret');

        try {
            $this->fs->read('../' . basename($outside) . '/secret.txt');
            self::fail('The read left the root.');
        } catch (MiddagInfrastructureException $middagInfrastructureException) {
            self::assertStringContainsString('escapes the filesystem root', $middagInfrastructureException->getMessage());
        } finally {
            $this->removeTree($outside);
        }
    }

    public function testNullByteInPathIsRejected(): void
    {
        $this->expectException(MiddagInfrastructureException::class);
        $this->fs->read("bad\0.txt");
    }

    public function testDotSegmentsAreNormalisedAway(): void
    {
        $this->fs->write('dir/./note.txt', 'x');

        // The `.` segment collapses, so both paths resolve to the same file.
        self::assertSame('x', $this->fs->read('dir/note.txt'));
    }

    public function testWriteFailsWhenParentPathIsAFile(): void
    {
        $this->fs->write('blocker', 'x');

        // `blocker` is a file, so the parent directory for `blocker/child.txt`
        // cannot be created.
        $this->expectException(MiddagInfrastructureException::class);
        $this->expectExceptionMessage('could not be created');
        $this->fs->write('blocker/child.txt', 'y');
    }

    public function testWriteFailsWhenTargetIsADirectory(): void
    {
        mkdir($this->root . '/adir', 0o775, true);

        $this->expectException(MiddagInfrastructureException::class);
        $this->expectExceptionMessage('could not be written');
        $this->fs->write('adir', 'x');
    }

    public function testAWriteThatStopsHalfwayKeepsTheFileThatWasThere(): void
    {
        if (!function_exists('proc_open') || PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('The limit on the size of a file needs a shell.');
        }

        $this->fs->write('report.txt', 'the content that was there');

        // `ulimit -f 8` stops the write after a few KiB, as a full disk does.
        $code = sprintf(
            'require %s; pcntl_signal(SIGXFSZ, SIG_IGN);'
            . ' try { (new %s(%s))->write("report.txt", str_repeat("x", 1_000_000), replace: true); echo "written"; }'
            . ' catch (%s) { echo "refused"; }',
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            LocalFilesystem::class,
            var_export($this->root, true),
            MiddagInfrastructureException::class,
        );

        if (!function_exists('pcntl_signal')) {
            self::markTestSkipped('The signal of the limit needs pcntl.');
        }

        $output = shell_exec(sprintf('ulimit -f 8; %s -r %s 2>/dev/null', escapeshellarg(PHP_BINARY), escapeshellarg($code)));

        self::assertSame('refused', $output);
        self::assertTrue($this->fs->read('report.txt') === 'the content that was there', 'The file that was there is kept.');
        self::assertSame(['report.txt'], array_values(array_diff(scandir($this->root) ?: [], ['.', '..'])), 'No temporary file stays.');
    }

    public function testAWriteKeepsThePermissionsOfTheFileItReplaces(): void
    {
        $this->fs->write('private.txt', 'one');
        chmod($this->root . '/private.txt', 0o600);

        $this->fs->write('private.txt', 'two', replace: true);
        clearstatcache();

        self::assertSame('two', $this->fs->read('private.txt'));
        self::assertSame(0o600, fileperms($this->root . '/private.txt') & 0o777);
    }

    public function testAWriteThroughALinkReplacesTheFileAndKeepsTheLink(): void
    {
        $this->fs->write('real.txt', 'one');
        symlink($this->root . '/real.txt', $this->root . '/link.txt');

        $this->fs->write('link.txt', 'two', replace: true);

        self::assertTrue(is_link($this->root . '/link.txt'));
        self::assertSame('two', $this->fs->read('real.txt'));
    }

    public function testAFileInADirectoryThatAcceptsNoNewFileIsWrittenOnlyWithTheRiskAccepted(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            self::markTestSkipped('root bypasses file permissions');
        }

        $this->fs->write('closed/file.txt', 'one');
        chmod($this->root . '/closed', 0o555);

        $accepting = new LocalFilesystem($this->root, acceptNotWhole: true);

        try {
            foreach ([true, false] as $replace) {
                self::assertSame('store_not_whole', $this->codeOf(fn () => $this->fs->write('closed/file.txt', 'two', $replace)));
                self::assertSame('store_not_whole', $this->codeOf(fn () => $this->fs->write('closed/new.txt', 'two', $replace)));
            }
            self::assertSame('one', $this->fs->read('closed/file.txt'));

            self::assertSame('conflict', $this->codeOf(static fn () => $accepting->write('closed/file.txt', 'two')));
            self::assertSame('one', $this->fs->read('closed/file.txt'));

            $accepting->write('closed/file.txt', 'two', replace: true);
            self::assertSame('two', $this->fs->read('closed/file.txt'));

            // Nothing is there to write into, and nothing can be created.
            $this->expectException(MiddagInfrastructureException::class);
            $this->expectExceptionMessage('could not be written');
            $accepting->write('closed/new.txt', 'two');
        } finally {
            chmod($this->root . '/closed', 0o775);
        }
    }

    public function testAReadOnlyFileIsStillRefused(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            self::markTestSkipped('root bypasses file permissions');
        }

        $this->fs->write('fixed.txt', 'one');
        chmod($this->root . '/fixed.txt', 0o444);

        try {
            $this->fs->write('fixed.txt', 'two', replace: true);
            self::fail('Expected MiddagInfrastructureException');
        } catch (MiddagInfrastructureException) {
            self::assertSame('one', $this->fs->read('fixed.txt'));
        }
    }

    public function testAFileLargerThanTheMemoryIsReadInPieces(): void
    {
        $file = fopen($this->root . '/video.bin', 'w');
        self::assertIsResource($file);
        ftruncate($file, 64 * 1024 * 1024);
        fclose($file);

        $process = $this->start(
            '$read = 0; foreach ($fs->open("video.bin")->pieces() as $piece) { $read += strlen($piece); }'
            . ' echo $read, " ", memory_get_peak_usage(true) < 24 * 1024 * 1024 ? "small" : "large";',
            ['-d', 'memory_limit=32M'],
        );

        self::assertSame(64 * 1024 * 1024 . ' small', $this->answerOf($process));
    }

    public function testAnOpenFileIsReadAfterTheFileIsDeleted(): void
    {
        $this->fs->write('note.txt', 'hello');
        $file = $this->fs->open('note.txt');

        $this->fs->delete('note.txt');

        self::assertSame('hello', implode('', [...$file->pieces()]));
        $file->close();
    }

    public function testATakenPathIsRefusedAsAConflictWithNoPathInTheText(): void
    {
        $this->fs->write('receipts/receipt.pdf', 'first');

        foreach (['second', 'first'] as $contents) {
            try {
                $this->fs->write('receipts/receipt.pdf', $contents);
                self::fail('Expected MiddagConflictException');
            } catch (MiddagConflictException $refusal) {
                self::assertSame(409, $refusal->getStatusCode());
                self::assertStringNotContainsString('receipt.pdf', $refusal->getMessage());
                self::assertStringNotContainsString($this->root, $refusal->getMessage());
            }
        }

        self::assertSame('first', $this->fs->read('receipts/receipt.pdf'));
        self::assertSame(['receipt.pdf'], $this->namesIn('receipts'), 'No temporary file stays.');
    }

    public function testALinkWithNoFileBehindItTakesTheName(): void
    {
        symlink($this->root . '/gone.txt', $this->root . '/link.txt');

        self::assertSame('conflict', $this->codeOf(fn () => $this->fs->write('link.txt', 'x')));
        self::assertSame(['link.txt'], $this->namesIn(''));
    }

    public function testANameTheDiskRefusesIsNotBlamedOnTheStore(): void
    {
        $this->expectException(MiddagInfrastructureException::class);
        $this->expectExceptionMessage('could not be written');

        try {
            $this->fs->write(str_repeat('n', 300), 'x');
        } finally {
            self::assertSame([], $this->namesIn(''));
        }
    }

    public function testOfTwentyProcessesThatWriteTheSamePathOnlyOneIsKept(): void
    {
        $processes = [];

        for ($writer = 1; $writer <= 20; ++$writer) {
            $processes[$writer] = $this->start(sprintf(
                'touch(%s); while (!is_file(%s)) { usleep(200); clearstatcache(); }'
                . ' echo $code(fn () => $fs->write("shared/report.txt", str_repeat(%s, 200_000)));',
                var_export($this->root . '/ready-' . $writer, true),
                var_export($this->root . '/go', true),
                var_export(chr(64 + $writer), true),
            ));
        }

        // Every process waits at the same line, so the writes start together.
        for ($wait = 0; $wait < 1_000 && count(glob($this->root . '/ready-*') ?: []) < 20; ++$wait) {
            usleep(10_000);
        }
        touch($this->root . '/go');

        $answers = array_map($this->answerOf(...), $processes);

        $winners = array_keys($answers, 'written', true);
        self::assertCount(1, $winners, implode(' ', $answers));
        self::assertCount(19, array_keys($answers, 'conflict', true), implode(' ', $answers));
        self::assertTrue($this->fs->read('shared/report.txt') === str_repeat(chr(64 + $winners[0]), 200_000));
        self::assertSame(['report.txt'], $this->namesIn('shared'), 'No temporary file stays.');
    }

    /**
     * @param list<string> $options
     */
    #[DataProvider('disksWithNoHardLinks')]
    public function testADiskWithNoHardLinksRefusesUntilTheRiskIsAccepted(array $options, string $prelude): void
    {
        $process = $this->start(
            'echo implode(" ", ['
            . '$code(fn () => $fs->write("a/report.txt", "first")),'
            . '$fs->exists("a/report.txt") ? "there" : "absent",'
            . '$code(fn () => $fs->write("a/other.txt", "asked", replace: true)),'
            . '$code(fn () => $accepting->write("a/report.txt", "first")),'
            . '$code(fn () => $accepting->write("a/report.txt", "second")),'
            . '$fs->read("a/report.txt"),'
            . ']);',
            $options,
            $prelude,
        );

        self::assertSame('store_not_in_one_step absent written written conflict first', $this->answerOf($process));
        self::assertSame(['other.txt', 'report.txt'], $this->namesIn('a'), 'No temporary file stays.');
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function disksWithNoHardLinks(): iterable
    {
        yield 'the function is disabled' => [['-d', 'disable_functions=link'], ''];

        yield 'the disk refuses every link' => [[], 'namespace Middag\Framework\Filesystem { function link(): bool { return false; } }'];
    }

    public function testAWriteIsComparedWithWhatWasGivenOnlyWhenAsked(): void
    {
        $process = $this->start(
            sprintf('$comparing = new %s(%s, compareAfterWrite: true);', LocalFilesystem::class, var_export($this->root, true))
            . 'echo implode(" ", ['
            . '(function () use ($comparing) { try { $comparing->write("a.txt", "given"); } catch (Middag\Framework\Filesystem\ContentsChangedException $e) { return $e->getErrorCode(); } })(),'
            . '$comparing->exists("a.txt") ? "there" : "absent",'
            . '$code(fn () => $fs->write("b.txt", "given")),'
            . ']);',
            prelude: 'namespace Middag\Framework\Filesystem { function hash_file(): string { return "other"; } }',
        );

        self::assertSame('contents_changed absent written', $this->answerOf($process));
        self::assertSame(['b.txt'], $this->namesIn(''), 'No temporary file stays.');
    }

    /** A folder that accepts no new file, with the risk accepted: the contents go into the file that is there. */
    #[DataProvider('writesThatWentWrong')]
    public function testAWriteThatWentWrongIsToldInAFolderThatAcceptsNoNewFileToo(string $function, string $expected): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            self::markTestSkipped('root bypasses file permissions');
        }

        $this->fs->write('closed/a.txt', 'before');
        chmod($this->root . '/closed', 0o555);

        try {
            $process = $this->start(
                sprintf('$store = new %s(%s, acceptNotWhole: true, compareAfterWrite: true);', LocalFilesystem::class, var_export($this->root, true))
                . 'try { $store->write("closed/a.txt", "given", replace: true); echo "written"; } catch (Throwable $e) { echo (new ReflectionClass($e))->getShortName(); }',
                prelude: "namespace Middag\\Framework\\Filesystem { {$function} }",
            );

            self::assertSame($expected, $this->answerOf($process));
        } finally {
            chmod($this->root . '/closed', 0o755);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function writesThatWentWrong(): iterable
    {
        yield 'what is there is not what was given' => ['function hash_file(): string { return "other"; }', 'ContentsChangedException'];

        // As a full disk answers: fewer bytes, and no error.
        yield 'a short write' => ['function file_put_contents(string $file, string $contents): int { return \file_put_contents($file, substr($contents, 1)); }', 'MiddagInfrastructureException'];

        yield 'none' => ['', 'written'];
    }

    public function testAShortWriteIsNotTakenForAWholeOne(): void
    {
        $process = $this->start(
            'echo $code(fn () => $fs->write("a.txt", "given")), " ", $fs->exists("a.txt") ? "there" : "absent";',
            prelude: 'namespace Middag\Framework\Filesystem { function file_put_contents(string $file, string $contents): int { return \file_put_contents($file, substr($contents, 1)); } }',
        );

        self::assertSame('failed absent', $this->answerOf($process));
    }

    public function testANameOfATemporaryFileIsRefused(): void
    {
        $this->expectException(MiddagInfrastructureException::class);
        $this->expectExceptionMessage('temporary file of the store');

        $this->fs->write('folder/.write-0123456789abcdef.tmp', 'x');
    }

    public function testAComparedWriteOfAGoodDiskGoesThrough(): void
    {
        $comparing = new LocalFilesystem($this->root, compareAfterWrite: true);
        $comparing->write('a.txt', 'given');

        self::assertSame('given', $comparing->read('a.txt'));
    }

    public function testTheTemporaryFileOfAProcessThatDiedLeavesAfterADay(): void
    {
        $old = ['.write-0123456789abcdef.tmp', '.0123456789abcdef.tmp', '.write-other.tmp', 'write-0123456789abcdef.tmp', '.write-0123456789abcdee.tmp.bak'];
        $recent = '.write-fedcba9876543210.tmp';

        foreach ([...$old, $recent] as $name) {
            file_put_contents($this->root . '/' . $name, 'x');
        }

        foreach ($old as $name) {
            touch($this->root . '/' . $name, time() - 2 * 86_400);
        }

        mkdir($this->root . '/.write-aaaaaaaaaaaaaaaa.tmp');
        touch($this->root . '/.write-aaaaaaaaaaaaaaaa.tmp', time() - 2 * 86_400);

        $elsewhere = $this->root . '/kept.txt';
        file_put_contents($elsewhere, 'x');
        touch($elsewhere, time() - 2 * 86_400);
        symlink($elsewhere, $this->root . '/.write-bbbbbbbbbbbbbbbb.tmp');

        // One write in a hundred looks.
        for ($write = 0; $write < 5000 && is_file($this->root . '/' . $old[0]); ++$write) {
            $this->fs->write('a.txt', 'x', replace: true);
        }

        $left = scandir($this->root) ?: [];
        self::assertNotContains($old[0], $left);
        self::assertSame([], array_diff([...\array_slice($old, 1), $recent, '.write-aaaaaaaaaaaaaaaa.tmp', '.write-bbbbbbbbbbbbbbbb.tmp', 'kept.txt'], $left));
    }

    public function testReadFailsWhenFileIsUnreadable(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            self::markTestSkipped('root bypasses file permissions');
        }

        $this->fs->write('secret.txt', 'x');
        chmod($this->root . '/secret.txt', 0o000);

        try {
            $this->fs->read('secret.txt');
            self::fail('Expected MiddagInfrastructureException');
        } catch (MiddagInfrastructureException $middagInfrastructureException) {
            self::assertStringContainsString('could not be read', $middagInfrastructureException->getMessage());
        } finally {
            chmod($this->root . '/secret.txt', 0o644);
        }
    }

    public function testOpenFailsWhenFileIsUnreadable(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            self::markTestSkipped('root bypasses file permissions');
        }

        $this->fs->write('secret.txt', 'x');
        chmod($this->root . '/secret.txt', 0o000);

        $this->expectException(MiddagInfrastructureException::class);
        $this->expectExceptionMessage('could not be read');
        $this->fs->open('secret.txt');
    }

    public function testDeleteFailsWhenUnlinkIsDenied(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            self::markTestSkipped('root bypasses file permissions');
        }

        mkdir($this->root . '/ro', 0o775, true);
        file_put_contents($this->root . '/ro/f.txt', 'x');
        // Read+execute but not write on the parent → unlink is denied.
        chmod($this->root . '/ro', 0o555);

        try {
            $this->fs->delete('ro/f.txt');
            self::fail('Expected MiddagInfrastructureException');
        } catch (MiddagInfrastructureException $middagInfrastructureException) {
            self::assertStringContainsString('could not be deleted', $middagInfrastructureException->getMessage());
        } finally {
            chmod($this->root . '/ro', 0o775);
        }
    }

    /**
     * A child process with `$fs`, `$accepting` (every risk declared) and
     * `$code`, which gives the code of a refusal or "written".
     *
     * @param list<string> $options
     *
     * @return array{resource, resource} the process and its output
     */
    private function start(string $body, array $options = [], string $prelude = ''): array
    {
        $code = sprintf(
            '%s namespace { require %s; $fs = new %s(%s); $accepting = new %3$s(%4$s, true, true);'
            . ' $code = static function (Closure $write): string {'
            . ' try { $write(); return "written"; } catch (\Middag\Framework\Exception\MiddagConflictException) { return "conflict"; } catch (%s $refusal) { return $refusal->getErrorCode() ?? "failed"; } };'
            . ' %s }',
            $prelude,
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            LocalFilesystem::class,
            var_export($this->root, true),
            MiddagInfrastructureException::class,
            $body,
        );

        $process = proc_open([PHP_BINARY, ...$options, '-r', $code], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);

        return [$process, $pipes[1]];
    }

    /**
     * @param array{resource, resource} $started
     */
    private function answerOf(array $started): string
    {
        $answer = (string) stream_get_contents($started[1]);
        fclose($started[1]);
        proc_close($started[0]);

        return $answer;
    }

    private function codeOf(Closure $write): ?string
    {
        try {
            $write();
        } catch (MiddagConflictException) {
            return 'conflict';
        } catch (MiddagInfrastructureException $refusal) {
            return $refusal->getErrorCode();
        }

        return 'written';
    }

    /**
     * @return list<string>
     */
    private function namesIn(string $directory): array
    {
        return array_values(array_diff(scandir($this->root . '/' . $directory) ?: [], ['.', '..']));
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.') {
                continue;
            }
            if ($entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeTree($path) : unlink($path);
        }

        rmdir($dir);
    }
}
