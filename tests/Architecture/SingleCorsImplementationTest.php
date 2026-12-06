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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * One CORS implementation: only the CORS listener names a CORS header in code
 * (comments and docblocks are not scanned).
 *
 * @internal
 */
#[CoversNothing]
final class SingleCorsImplementationTest extends TestCase
{
    private const string OWNER = 'Http/EventListener/CorsListener.php';

    #[Test]
    public function noSecondCorsCodePathInSrc(): void
    {
        $root = \dirname(__DIR__, 2) . '/src/';
        $found = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            $relative = substr($file->getPathname(), \strlen($root));

            if (self::OWNER !== $relative && self::namesACorsHeader((string) file_get_contents($file->getPathname()))) {
                $found[] = $relative;
            }
        }

        self::assertSame([], $found, 'CORS headers are written only by ' . self::OWNER . '.');
    }

    #[Test]
    public function theScanSeesAHeaderInCodeAndNotInAComment(): void
    {
        self::assertTrue(self::namesACorsHeader('<?php $r->headers->set("Access-Control-Allow-Origin", "*");'));
        self::assertFalse(self::namesACorsHeader('<?php /** Access-Control-Allow-Origin */ // access-control-max-age'));
    }

    private static function namesACorsHeader(string $source): bool
    {
        foreach (token_get_all($source) as $token) {
            if (\is_array($token) && \T_CONSTANT_ENCAPSED_STRING === $token[0] && 1 === preg_match('/access-control-/i', $token[1])) {
                return true;
            }
        }

        return false;
    }
}
