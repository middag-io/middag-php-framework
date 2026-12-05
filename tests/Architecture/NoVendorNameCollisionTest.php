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
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\HttpKernel\HttpKernel;

/**
 * FW-001 "Name clash": no class, interface, trait or enum of the framework
 * has the short name of a type of Symfony's HttpKernel component, so a
 * reader who knows Symfony never takes one for the other.
 *
 * @internal
 */
#[CoversNothing]
final class NoVendorNameCollisionTest extends TestCase
{
    #[Test]
    public function noFrameworkTypeSharesAShortNameWithAnHttpKernelType(): void
    {
        $vendor = self::shortNames(dirname((string) (new ReflectionClass(HttpKernel::class))->getFileName()), skip: '/Tests/');
        $framework = self::shortNames(dirname(__DIR__, 2) . '/src');

        self::assertContains('KernelInterface', array_keys($vendor), 'the HttpKernel scan is broken');
        self::assertGreaterThan(100, count($framework), 'the src scan is broken');

        $clashes = array_intersect_key($framework, $vendor);
        $report = [];

        foreach ($clashes as $name => $path) {
            $report[] = sprintf('%s (%s) clashes with %s', $name, $path, $vendor[$name]);
        }

        self::assertSame([], $report, implode("\n", $report));
    }

    /**
     * Short name => file of every PHP type declared under `$dir`.
     *
     * @return array<string, string>
     */
    private static function shortNames(string $dir, ?string $skip = null): array
    {
        $names = [];

        /** @var iterable<string, SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $path => $file) {
            if ('php' !== $file->getExtension() || ($skip !== null && str_contains($path, $skip))) {
                continue;
            }

            if (1 === preg_match('/^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', (string) file_get_contents($path), $match)) {
                $names[$match[1]] = $path;
            }
        }

        return $names;
    }
}
