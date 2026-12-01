<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture;

use Middag\Framework\Exception\MiddagException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Throwable;

/**
 * The single exception root, made executable: every throwable class declared
 * in `src/` is the {@see MiddagException} root or descends from it. A class
 * that extends an SPL or vendor exception directly would reach the kernel as
 * a generic server error.
 *
 * @internal
 */
#[CoversNothing]
final class ExceptionRootTest extends TestCase
{
    #[Test]
    public function everyThrowableInSrcDescendsFromTheMiddagRoot(): void
    {
        $src = dirname(__DIR__, 2) . '/src';
        $seen = 0;
        $offenders = [];

        /** @var iterable<string, SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $path => $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            $code = (string) file_get_contents($path);

            if (1 !== preg_match('/^(?:final\s+|abstract\s+)*class\s+\w+\s+extends\s+\\\\?\w*(?:Exception|Error)\b/m', $code)) {
                continue;
            }

            $relative = substr($path, strlen($src) + 1, -4);
            $class = 'Middag\\Framework\\' . str_replace('/', '\\', $relative);

            if (!class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            if (!$reflection->implementsInterface(Throwable::class)) {
                continue;
            }

            ++$seen;

            if (MiddagException::class !== $class && !$reflection->isSubclassOf(MiddagException::class)) {
                $offenders[] = $class;
            }
        }

        self::assertGreaterThan(0, $seen, 'no exception class found: the scan is broken');
        self::assertSame([], $offenders, "Exceptions in src/ that do not extend MiddagException:\n" . implode("\n", $offenders));
    }
}
