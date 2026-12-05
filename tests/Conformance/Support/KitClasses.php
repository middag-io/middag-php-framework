<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Support;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * Finds the conformance kit classes under `src/`: the abstract test cases whose
 * file sits in a `Conformance` directory and whose name ends in
 * `ConformanceTestCase`.
 *
 * @internal
 */
final class KitClasses
{
    /**
     * @return list<class-string<TestCase>>
     */
    public static function all(): array
    {
        $source = \dirname(__DIR__, 3) . '/src';
        $classes = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source)) as $file) {
            $path = $file->getPathname();

            if (!str_ends_with($path, 'ConformanceTestCase.php') || !str_contains($path, '/Conformance/')) {
                continue;
            }

            $class = 'Middag\Framework\\' . str_replace('/', '\\', substr($path, \strlen($source) + 1, -4));

            if (class_exists($class) && is_subclass_of($class, TestCase::class) && (new ReflectionClass($class))->isAbstract()) {
                $classes[] = $class;
            }
        }

        sort($classes);

        return $classes;
    }
}
