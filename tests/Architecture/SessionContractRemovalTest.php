<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * `src/` has no session interface, native or array session, flash bag, session
 * start, flash or CSRF middleware, CSRF manager or standalone kernel of its
 * own: the session is Symfony's and the kernel is Symfony's `HttpKernel`, and
 * no alias stands in for the old types. The old names are assembled from parts
 * here, so this file does not name them either.
 *
 * @internal
 */
#[CoversNothing]
final class SessionContractRemovalTest extends TestCase
{
    #[Test]
    public function srcHasNoSessionOrKernelTypeOfItsOwn(): void
    {
        $root = \dirname(__DIR__, 2) . '/src/Http/';

        foreach ($this->removedFiles() as $file) {
            $this->assertFileDoesNotExist($root . $file);
        }
    }

    #[Test]
    public function nothingInSrcNamesTheOldTypes(): void
    {
        // A name Symfony also has (the session interface, the flash bag, the CSRF
        // manager) is matched by its namespace in this library.
        $shared = ['SessionInterface', 'FlashBag', 'CsrfTokenManager'];
        $names = [];

        foreach ($this->removedFiles() as $file) {
            $name = basename($file, '.php');
            $names[] = \in_array($name, $shared, true)
                ? 'Middag\\\Framework\\\Http\\\\' . preg_quote(str_replace('/', '\\\\', \dirname($file)), '/') . '\\\\' . $name
                : $name;
        }

        $pattern = '/\b(?:' . implode('|', $names) . ')\b/';
        $offenders = [];

        /** @var iterable<string, SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src', FilesystemIterator::SKIP_DOTS));

        foreach ($files as $path => $file) {
            if ('php' === $file->getExtension() && 1 === preg_match($pattern, (string) file_get_contents($path))) {
                $offenders[] = substr($path, \strlen(\dirname(__DIR__, 2)) + 1);
            }
        }

        $this->assertSame([], $offenders, 'a file in src/ still names a type that no longer exists');
    }

    /**
     * @return list<string> paths under src/Http/
     */
    private function removedFiles(): array
    {
        return [
            implode('', ['Contract/Session', 'Interface.php']),
            implode('', ['Session/Native', 'Session.php']),
            implode('', ['Session/Native', 'SessionOptions.php']),
            implode('', ['Session/Array', 'Session.php']),
            implode('', ['Session/Flash', 'Bag.php']),
            implode('', ['Middleware/StartSession', 'Middleware.php']),
            implode('', ['Middleware/ShareFlash', 'Middleware.php']),
            implode('', ['Middleware/VerifyCsrf', 'Middleware.php']),
            implode('', ['Security/Csrf', 'TokenManager.php']),
            implode('', ['Standalone', 'Kernel.php']),
        ];
    }
}
