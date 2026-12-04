<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Security;

use FilesystemIterator;
use Middag\Framework\Security\HmacSignatureVerifier;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * FW-023: the hasher port is Symfony's interface, the default is Symfony's
 * NativePasswordHasher, and the framework declares no hasher type of its own.
 *
 * @internal
 */
#[CoversNothing]
final class PasswordHasherBindingTest extends TestCase
{
    #[Test]
    public function theDefaultIsSymfonysNativeHasherBehindSymfonysInterface(): void
    {
        $hasher = new NativePasswordHasher();

        self::assertInstanceOf(PasswordHasherInterface::class, $hasher);
        self::assertSame(4096, PasswordHasherInterface::MAX_PASSWORD_LENGTH);
    }

    #[Test]
    public function theFrameworkDeclaresNoHasherType(): void
    {
        self::assertFalse(interface_exists('Middag\Framework\Security\Contract\PasswordHasherInterface'));
        self::assertFalse(class_exists('Middag\Framework\Security\NativePasswordHasher'));

        // No file under src/ declares a hasher (own interface, own class, no alias).
        $src = dirname((new ReflectionClass(HmacSignatureVerifier::class))->getFileName(), 2);
        $offenders = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            if (preg_match('/^\s*(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface)\s+\w*PasswordHasher\w*/m', (string) file_get_contents($file->getPathname()))) {
                $offenders[] = $file->getPathname();
            }
        }

        self::assertSame([], $offenders);
    }
}
