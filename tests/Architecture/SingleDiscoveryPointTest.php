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

use Middag\Framework\Http\ArgumentResolver\ArgumentResolverDefinitions;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * One discovery point: in the composition (`src/Kernel` and `src/Runtime`),
 * only `ServiceDiscovery` scans a directory for classes, and the routes come
 * from the services tagged `routing.controller`, never from a route directory
 * scan.
 *
 * @internal
 */
#[CoversNothing]
final class SingleDiscoveryPointTest extends TestCase
{
    /** Calls that list a directory. */
    private const string SCAN = '/\b(?:RecursiveDirectoryIterator|DirectoryIterator|FilesystemIterator|Finder|glob|scandir|opendir)\b/';

    /** The discovery itself, and the hookfile kit, which reads fixture files. */
    private const array DATA_READERS = [
        'Kernel/ServiceDiscovery.php',
        'Kernel/Conformance/HookfileLoaderConformanceTestCase.php',
    ];

    #[Test]
    public function onlyServiceDiscoveryScansADirectoryInTheComposition(): void
    {
        $found = [];

        foreach (['Kernel', 'Runtime'] as $area) {
            foreach ($this->files($area) as $relative => $code) {
                if (!\in_array($relative, self::DATA_READERS, true) && 1 === preg_match(self::SCAN, $code)) {
                    $found[] = $relative;
                }
            }
        }

        self::assertSame([], $found);
    }

    #[Test]
    public function theCompositionNeverScansARouteDirectory(): void
    {
        $callers = [];

        foreach (['Kernel', 'Runtime'] as $area) {
            foreach ($this->files($area) as $relative => $code) {
                if (str_contains($code, 'discoverRoutes(')) {
                    $callers[] = $relative;
                }
            }
        }

        self::assertSame([], $callers);
    }

    #[Test]
    public function aRouteClassIsTaggedRoutingController(): void
    {
        $code = (string) file_get_contents((string) (new ReflectionClass(ArgumentResolverDefinitions::class))->getFileName());

        self::assertStringContainsString("addTag('routing.controller')", $code);
    }

    /**
     * @return array<string, string> path under `src/` => code without comments
     */
    private function files(string $area): array
    {
        $root = \dirname(__DIR__, 2) . '/src/';
        $files = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $area, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            $code = '';

            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (!\is_array($token) || !\in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true)) {
                    $code .= \is_array($token) ? $token[1] : $token;
                }
            }

            $files[substr($file->getPathname(), \strlen($root))] = $code;
        }

        ksort($files);

        return $files;
    }
}
