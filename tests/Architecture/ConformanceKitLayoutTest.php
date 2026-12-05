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
use Middag\Framework\Tests\Conformance\Support\KitClasses;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The conformance kit is a part of the package: a host extends it from its own
 * tests, so every kit class sits in a `Conformance` namespace under `src/`,
 * autoloads through the package's PSR-4 map and never through `autoload-dev`.
 * It is abstract, extends `TestCase`, and its test methods are `final`, so a
 * subclass cannot weaken a clause.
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

    /**
     * @param class-string $kit
     */
    #[Test]
    #[DataProvider('kits')]
    public function everyKitClassIsAbstractExtendsTestCaseAndSitsInAConformanceNamespaceUnderSrc(string $kit): void
    {
        $class = new ReflectionClass($kit);

        $this->assertTrue($class->isAbstract(), $kit . ' must be abstract');
        $this->assertTrue($class->isSubclassOf(TestCase::class), $kit . ' must extend TestCase');
        $this->assertContains('Conformance', explode('\\', $class->getNamespaceName()), $kit . ' must sit in a Conformance namespace');
        $this->assertStringStartsWith(dirname(__DIR__, 2) . '/src/', (string) $class->getFileName());
        $this->assertStringContainsString('/Conformance/', (string) $class->getFileName());
    }

    /**
     * @param class-string $kit
     */
    #[Test]
    #[DataProvider('kits')]
    public function everyTestMethodOfAKitClassIsFinal(string $kit): void
    {
        $class = new ReflectionClass($kit);
        $tests = 0;

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $kit) {
                continue;
            }

            $this->assertTrue($method->isFinal(), $kit . '::' . $method->getName() . '() is public and must be final');

            if ([] !== $method->getAttributes(Test::class)) {
                ++$tests;
            }
        }

        $this->assertGreaterThan(0, $tests, $kit . ' declares no clause of its own');
    }

    /**
     * @param class-string $kit
     */
    #[Test]
    #[DataProvider('kits')]
    public function everyKitClassAutoloadsFromSrcAndNotFromAutoloadDev(string $kit): void
    {
        foreach (spl_autoload_functions() as $loader) {
            if (is_array($loader) && $loader[0] instanceof ClassLoader) {
                $file = $loader[0]->findFile($kit);
                $this->assertIsString($file, $kit);
                $this->assertStringContainsString('/src/', $file);
                $this->assertStringNotContainsString('/tests/', $file);

                return;
            }
        }

        $this->fail('No Composer class loader is registered.');
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function kits(): iterable
    {
        foreach (KitClasses::all() as $kit) {
            yield (new ReflectionClass($kit))->getShortName() => [$kit];
        }
    }

    #[Test]
    public function noAutoloadDevPrefixCoversSrc(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        foreach ($composer['autoload-dev']['psr-4'] ?? [] as $path) {
            $this->assertStringNotContainsString('src', (string) $path);
        }
    }
}
