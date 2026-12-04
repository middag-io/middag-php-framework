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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * `src/` has no session interface, `NativeSession`, `ArraySession`, session
 * start middleware or flash bag of its own: the session is Symfony's, and no
 * alias stands in for the old types.
 *
 * @internal
 */
#[CoversNothing]
#[Group('pending-removal')]
final class SessionContractRemovalTest extends TestCase
{
    #[Test]
    public function srcHasNoSessionTypeOfItsOwn(): void
    {
        $this->assertFileDoesNotExist(\dirname(__DIR__, 2) . '/src/Http/Contract/SessionInterface.php');
        $this->assertFileDoesNotExist(\dirname(__DIR__, 2) . '/src/Http/Session/NativeSession.php');
        $this->assertFileDoesNotExist(\dirname(__DIR__, 2) . '/src/Http/Session/ArraySession.php');
        $this->assertFileDoesNotExist(\dirname(__DIR__, 2) . '/src/Http/Session/FlashBag.php');
        $this->assertFileDoesNotExist(\dirname(__DIR__, 2) . '/src/Http/Session/NativeSessionOptions.php');
        $this->assertFileDoesNotExist(\dirname(__DIR__, 2) . '/src/Http/Middleware/StartSessionMiddleware.php');
        $this->assertFileDoesNotExist(\dirname(__DIR__, 2) . '/src/Http/Middleware/ShareFlashMiddleware.php');
    }

    #[Test]
    public function nothingInSrcNamesTheOldTypes(): void
    {
        $pattern = '/Http\\\Session\\\FlashBag\b|Http\\\Contract\\\SessionInterface|class\s+NativeSession\b|class\s+ArraySession\b|class\s+StandaloneKernel\b|StartSessionMiddleware/';
        $offenders = [];

        /** @var iterable<string, SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src', FilesystemIterator::SKIP_DOTS));

        foreach ($files as $path => $file) {
            if ('php' === $file->getExtension() && 1 === preg_match($pattern, (string) file_get_contents($path))) {
                $offenders[] = substr($path, \strlen(\dirname(__DIR__, 2)) + 1);
            }
        }

        $this->assertSame([], $offenders, 'a file in src/ still names a session type that no longer exists');
    }
}
