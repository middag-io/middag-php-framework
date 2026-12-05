<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Conformance;

use Middag\Framework\Kernel\Contract\HookfileLoaderInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The hookfile loader conformance kit (FW-024): every host that discovers
 * hookfiles through its own {@see HookfileLoaderInterface} extends this class
 * and supplies a loader that discovers the `.php` files of one directory.
 *
 * Each clause writes its own files into a new directory under the system
 * temporary directory and removes them afterwards.
 *
 * @api
 */
abstract class HookfileLoaderConformanceTestCase extends TestCase
{
    #[Test]
    final public function discoverListsTheAbsolutePathsOfTheHookfilesAndNothingElse(): void
    {
        $this->inDirectory(function (string $directory, array $files): void {
            $found = $this->createLoader($directory)->discover();

            $paths = array_map(static fn (string $path): string => (string) realpath($path), $found);
            $expected = array_map(static fn (string $path): string => (string) realpath($path), [$files['good'], $files['second'], $files['broken']]);
            sort($paths);
            sort($expected);

            $this->assertSame($expected, $paths);

            foreach ($found as $path) {
                $this->assertTrue(str_starts_with($path, '/') || 1 === preg_match('~^[A-Za-z]:[\\\/]~', $path), 'Not absolute: ' . $path);
            }
        });
    }

    #[Test]
    final public function loadReturnsTrueForAGoodFileAndRunsIt(): void
    {
        $this->inDirectory(function (string $directory, array $files, string $marker): void {
            $loader = $this->createLoader($directory);

            $this->assertFalse(\defined($marker));
            $this->assertTrue($loader->load($files['good']));
            $this->assertTrue(\defined($marker . '_GOOD'), 'The hookfile must have run.');
        });
    }

    #[Test]
    final public function aFileThatThrowsIsSuspendedAndNotRethrown(): void
    {
        $this->inDirectory(function (string $directory, array $files): void {
            $loader = $this->createLoader($directory);

            $this->assertFalse($loader->load($files['broken']));
        });
    }

    #[Test]
    final public function aGoodFileStillLoadsAfterABrokenOne(): void
    {
        $this->inDirectory(function (string $directory, array $files, string $marker): void {
            $loader = $this->createLoader($directory);

            $this->assertFalse($loader->load($files['broken']));
            $this->assertTrue($loader->load($files['second']));
            $this->assertTrue(\defined($marker . '_SECOND'));
        });
    }

    abstract protected function createLoader(string $directory): HookfileLoaderInterface;

    /**
     * @param callable(string, array{good: string, second: string, broken: string}, string): void $clause
     */
    private function inDirectory(callable $clause): void
    {
        $unique = bin2hex(random_bytes(6));
        $marker = 'MFW_KIT_HOOK_' . strtoupper($unique);
        $directory = sys_get_temp_dir() . '/mfw-kit-hooks-' . $unique;
        mkdir($directory, 0o777, true);

        $files = [
            'good' => $directory . '/good.php',
            'second' => $directory . '/second.php',
            'broken' => $directory . '/broken.php',
        ];
        file_put_contents($files['good'], "<?php\ndefine('{$marker}_GOOD', 1);\n");
        file_put_contents($files['second'], "<?php\ndefine('{$marker}_SECOND', 1);\n");
        file_put_contents($files['broken'], "<?php\nthrow new \\" . RuntimeException::class . "('broken hookfile');\n");
        file_put_contents($directory . '/notes.txt', 'not a hookfile');

        try {
            $clause($directory, $files, $marker);
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($directory);
        }
    }
}
