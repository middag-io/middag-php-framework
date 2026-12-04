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

use Composer\Autoload\ClassLoader;
use Middag\Framework\Http\Security\Conformance\AccessConformanceTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The access conformance kit is a part of the package: a host extends it from
 * its own tests, so it must autoload through the package's PSR-4 map and never
 * through `autoload-dev`.
 *
 * @internal
 */
#[CoversNothing]
final class ConformanceKitLayoutTest extends TestCase
{
    #[Test]
    public function theKitIsAnAbstractClassUnderSrc(): void
    {
        $class = new ReflectionClass(AccessConformanceTestCase::class);

        $this->assertTrue($class->isAbstract());
        $this->assertStringStartsWith(dirname(__DIR__, 2) . '/src/Http/Security/Conformance/', (string) $class->getFileName());
    }

    #[Test]
    public function theKitResolvesThroughTheProductionPsr4Map(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('src/', $composer['autoload']['psr-4']['Middag\Framework\\'] ?? null);

        foreach ($composer['autoload-dev']['psr-4'] ?? [] as $prefix => $path) {
            $this->assertStringNotContainsString('src', (string) $path);
            $this->assertFalse(str_starts_with(AccessConformanceTestCase::class, (string) $prefix), 'The kit must not live under an autoload-dev prefix.');
        }

        foreach (spl_autoload_functions() as $loader) {
            if (is_array($loader) && $loader[0] instanceof ClassLoader) {
                $file = $loader[0]->findFile(AccessConformanceTestCase::class);
                $this->assertIsString($file);
                $this->assertStringContainsString('/src/Http/Security/Conformance/', $file);

                return;
            }
        }

        $this->fail('No Composer class loader is registered.');
    }
}
